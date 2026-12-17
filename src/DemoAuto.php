<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

require_once __DIR__.'/PhoneGateway.php';

require_once __DIR__.'/SmsCompliance.php';

use PDO;
use RuntimeException;

/**
 * Otomatik demo: demo başvurusundaki cep telefonuna tek kullanımlık kod gider. Başvuran kişi telefonunda kodu girip
 * VetZimo Kullanım Sözleşmesini okuyup imzalarsa bayi hesabı ve (varsayılan) 14 günlük demo kendiliğinden açılır;
 * şifresini belirleyerek hemen giriş yapar. Kod gönderimi merkezin seçtiği bayinin telefon hattından (Telefon Bağlantısı)
 * yapılır. Hat tanımlı değilse ya da otomatik demo kapalıysa başvuru eskisi gibi yönetici onayına düşer.
 */
final class DemoAuto
{
    private const SETTINGS_ID = '00000000000000000000000000000007';
    private const TTL = 900;            // kod 15 dakika geçerli
    private const MAX_ATTEMPTS = 5;
    private const MAX_SENDS = 3;

    public function __construct(private readonly PDO $db, private readonly string $secret) {}

    public function settings(): array
    {
        $q = $this->db->prepare("SELECT payload FROM center_management WHERE id=? AND kind='demo_auto'");
        $q->execute([self::SETTINGS_ID]);
        $s = json_decode((string)$q->fetchColumn(), true) ?: [];
        return ['enabled' => ($s['enabled'] ?? true) === true, 'days' => (int)($s['days'] ?? 14), 'plan' => (string)($s['plan'] ?? ''),
            'linePartner' => (string)($s['linePartner'] ?? '') ?: $this->centerLine()];
    }

    /** Otomatik demo için ayrı hat seçilmemişse merkez mesaj hattı (Merkez iletişim) kullanılır. */
    private function centerLine(): string
    {
        $raw = $this->db->query("SELECT payload FROM center_management WHERE id='00000000000000000000000000000008' AND kind='center_contact'")->fetchColumn();
        return (string)((json_decode((string)$raw, true) ?: [])['linePartner'] ?? '');
    }

    public function saveSettings(object $body, Commerce $commerce): array
    {
        $days = filter_var($body->days ?? 14, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 90]]);
        if (!$days) throw new RuntimeException('Demo süresi 1–90 gün olmalıdır.', 422);
        $plan = is_string($body->plan ?? null) ? $body->plan : '';
        if ($plan !== '' && !isset($commerce->catalog()[$plan])) throw new RuntimeException('Paket bulunamadı.', 422);
        $line = is_string($body->linePartner ?? null) ? $body->linePartner : '';
        if ($line !== '') {
            $q = $this->db->prepare('SELECT 1 FROM partner_account WHERE id=? AND active=1');
            $q->execute([$line]);
            if (!$q->fetchColumn()) throw new RuntimeException('Kod gönderecek bayi bulunamadı.', 422);
        }
        $payload = ['enabled' => ($body->enabled ?? false) === true, 'days' => $days, 'plan' => $plan, 'linePartner' => $line];
        $this->db->prepare("INSERT INTO center_management(id,kind,payload) VALUES (?,'demo_auto',?) ON DUPLICATE KEY UPDATE payload=VALUES(payload)")
            ->execute([self::SETTINGS_ID, json_encode($payload, JSON_THROW_ON_ERROR)]);
        return $this->overview();
    }

    /** Merkez paneli: ayarlar, seçilebilir paketler ve hat bayileri, son otomatik demolar. */
    public function overview(): array
    {
        $s = $this->settings();
        $lines = $this->db->query("SELECT p.id,p.name,COUNT(d.id) phones,MAX(d.last_seen) seen FROM partner_account p
            JOIN phone_device d ON d.partner_id=p.id AND d.token_hash IS NOT NULL AND d.revoked_at IS NULL WHERE p.active=1 GROUP BY p.id,p.name ORDER BY p.name LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        $recent = $this->db->query('SELECT v.lead_id,l.clinic,l.name,v.sent_at,v.verified_at,v.attempts,v.partner_id FROM demo_verification v
            JOIN clinic_lead l ON l.id=v.lead_id ORDER BY v.sent_at DESC LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($recent as &$r) { $r['sent_at'] = (int)$r['sent_at']; $r['verified_at'] = $r['verified_at'] === null ? null : (int)$r['verified_at']; $r['attempts'] = (int)$r['attempts']; }
        unset($r);
        $viaNetgsm = (new SmsProvider($this->db))->centerVia('sms') === 'netgsm';
        $ready = $s['enabled'] && ($s['linePartner'] !== '' || $viaNetgsm);
        $lineName = '';
        if ($s['linePartner'] !== '') { $n = $this->db->prepare('SELECT name FROM partner_account WHERE id=?'); $n->execute([$s['linePartner']]); $lineName = (string)$n->fetchColumn(); }
        return ['settings' => $s + ['lineName' => $lineName], 'ready' => $ready, 'viaNetgsm' => $viaNetgsm, 'lines' => array_map(static fn($l) => ['id' => $l['id'], 'name' => $l['name'], 'phones' => (int)$l['phones'], 'seen' => (int)$l['seen']], $lines), 'recent' => $recent];
    }

    private function code(string $lead, string $code): string { return hash_hmac('sha256', $lead.'|'.$code, $this->secret.'|demo-auto'); }

    /** Başvuru kaydedildikten sonra: otomatik demo açıksa koda gönder. Dönen 'verify' true ise sayfa doğrulama adımına geçer. */
    public function start(string $leadId, PhoneGateway $gateway, int $now, bool $resend = false): array
    {
        $s = $this->settings();
        // Kod merkez SMS yolundan gider: Netgsm seçiliyse doğrudan, değilse seçilen telefon hattından.
        $line = (new SmsProvider($this->db))->centerPartner('sms', $s['linePartner']);
        if (!$s['enabled'] || $line === '') return ['verify' => false];
        $q = $this->db->prepare("SELECT id,kind,phone,email,stage FROM clinic_lead WHERE id=?");
        $q->execute([$leadId]);
        $lead = $q->fetch(PDO::FETCH_ASSOC);
        if (!$lead || !in_array($lead['kind'], ['demo', 'trial'], true) || $lead['stage'] === 'lost') return ['verify' => false];
        $phone = DealerLogin::normalizePhone((string)$lead['phone']);
        if ($phone === '') return ['verify' => false];
        // Aynı telefon için zaten açılmış bir bayi varsa ikinci demo açılmaz; başvuru yönetici incelemesine kalır.
        $exists = $this->db->prepare("SELECT 1 FROM identity_account a JOIN identity_membership m ON m.account_id=a.id AND m.role='dealer' WHERE a.kind='phone' AND a.identifier=? LIMIT 1");
        $exists->execute([$phone]);
        if ($exists->fetchColumn()) return ['verify' => false, 'reason' => 'existing'];
        $mail = $this->db->prepare('SELECT 1 FROM partner_account WHERE email=? LIMIT 1');
        $mail->execute([strtolower(trim((string)$lead['email']))]);
        if ($mail->fetchColumn()) return ['verify' => false, 'reason' => 'existing'];
        $recent = $this->db->prepare('SELECT COUNT(*) FROM demo_verification WHERE phone=? AND sent_at>?');
        $recent->execute([$phone, $now - 86400]);
        $row = $this->db->prepare('SELECT * FROM demo_verification WHERE lead_id=?');
        $row->execute([$leadId]);
        $current = $row->fetch(PDO::FETCH_ASSOC);
        if ($current && $current['verified_at'] !== null) throw new RuntimeException('Bu başvuru için demo zaten açıldı.', 409);
        if (!$current && (int)$recent->fetchColumn() >= 3) return ['verify' => false, 'reason' => 'limit'];
        if ($current && !$resend) return ['verify' => true, 'phone' => self::mask($phone), 'expires' => (int)$current['expires']];
        if ($current && ((int)$current['sends'] >= self::MAX_SENDS || $now - (int)$current['sent_at'] < 60)) throw new RuntimeException('Yeni kod için biraz bekleyin.', 429);
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->db->prepare('INSERT INTO demo_verification(lead_id,phone,code_hash,expires,attempts,sends,sent_at) VALUES (?,?,?,?,0,1,?)
            ON DUPLICATE KEY UPDATE code_hash=VALUES(code_hash),expires=VALUES(expires),attempts=0,sends=sends+1,sent_at=VALUES(sent_at)')
            ->execute([$leadId, $phone, $this->code($leadId, $code), $now + self::TTL, $now]);
        $gateway->enqueue($line, 'sms', $phone, 'VetZimo demo doğrulama kodunuz: '.$code.' (15 dakika geçerlidir). Bu kodu kimseyle paylaşmayın.',
            'center', 'demo:'.$leadId.':'.$now, 0, $now, $now + self::TTL, 'Otomatik demo');
        return ['verify' => true, 'phone' => self::mask($phone), 'expires' => $now + self::TTL];
    }

    /**
     * Başvuru gelince (otomatik demo açıksa): bayi hesabı + demo dönemi hemen açılır, yönetici onayındaki aynı aktivasyon
     * bağlantısı e-posta ve SMS ile aynı anda gönderilir. Bağlantı şifre belirleme + telefondan imzalanan Kullanım Sözleşmesi
     * (kabul formu) sayfasını açar; sözleşme imzalanmadan hesap kullanılamaz. Uygun değilse başvuru yönetici onayına kalır.
     * @return array{auto:bool,reason?:string,mail?:string,sms?:string,phone?:string}
     */
    public function startLink(string $leadId, Center $center, Commerce $commerce, CenterContact $contact, PhoneGateway $gateway, string $origin, int $now): array
    {
        // Aynı anda gelen farklı başvurular kayıt kontrolünde (boşluk kilitleri) çakışabilir; veritabanı kilitlenmesinde
        // işlem tamamen geri alındığı için güvenle birkaç kez yeniden denenir.
        for ($try = 1; ; $try++) {
            try { return $this->openLink($leadId, $center, $commerce, $contact, $gateway, $origin, $now); }
            catch (\PDOException $e) {
                if ($try >= 5 || !in_array((int)($e->errorInfo[1] ?? 0), [1213, 1205], true)) throw $e;
                usleep(random_int(20000, 120000) * $try);
            }
        }
    }

    private function openLink(string $leadId, Center $center, Commerce $commerce, CenterContact $contact, PhoneGateway $gateway, string $origin, int $now): array
    {
        $s = $this->settings();
        if (!$s['enabled']) return ['auto' => false];
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT * FROM clinic_lead WHERE id=? FOR UPDATE');
            $q->execute([$leadId]);
            $lead = $q->fetch(PDO::FETCH_ASSOC);
            if (!$lead || !in_array($lead['kind'], ['demo', 'trial'], true) || $lead['stage'] === 'lost') { $this->db->rollBack(); return ['auto' => false]; }
            $phone = DealerLogin::normalizePhone((string)$lead['phone']);
            $email = strtolower(trim((string)$lead['email']));
            if ($phone === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) { $this->db->rollBack(); return ['auto' => false, 'reason' => 'contact']; }
            $prior = $this->db->prepare('SELECT 1 FROM clinic_lead_review WHERE lead_id=? AND trial_partner IS NOT NULL LIMIT 1');
            $prior->execute([$leadId]);
            if ($prior->fetchColumn()) { $this->db->rollBack(); return ['auto' => false, 'reason' => 'done']; }
            // Aynı telefon / e-posta ile açılmış bayi varsa ikinci demo açılmaz; başvuru yönetici incelemesine kalır.
            $exists = $this->db->prepare("SELECT 1 FROM identity_account a JOIN identity_membership m ON m.account_id=a.id AND m.role='dealer' WHERE a.kind='phone' AND a.identifier=? LIMIT 1");
            $exists->execute([$phone]);
            $mail = $this->db->prepare('SELECT 1 FROM partner_account WHERE email=? LIMIT 1');
            $mail->execute([$email]);
            if ($exists->fetchColumn() || $mail->fetchColumn()) { $this->db->rollBack(); return ['auto' => false, 'reason' => 'existing']; }
            $recent = $this->db->prepare('SELECT COUNT(*) FROM demo_verification WHERE phone=? AND sent_at>?');
            $recent->execute([$phone, $now - 86400]);
            if ((int)$recent->fetchColumn() >= 3) { $this->db->rollBack(); return ['auto' => false, 'reason' => 'limit']; }
            $actor = ['account_id' => 'otomatik-demo', 'identifier' => 'Otomatik demo (e-posta + SMS bağlantısı)'];
            $created = $center->create($actor, (object)['name' => $lead['clinic'], 'phone' => $lead['phone'], 'email' => $email], $now, false);
            $plan = $s['plan'] !== '' && isset($commerce->catalog()[$s['plan']]) ? $s['plan'] : ($lead['plan_id'] !== '' && isset($commerce->catalog()[$lead['plan_id']]) ? $lead['plan_id'] : (string)array_key_first($commerce->publishedCatalog()));
            $start = (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->setTime(0, 0);
            $commerce->assign((object)['partnerId' => $created['id'], 'plan' => $plan, 'kind' => 'trial',
                'starts_on' => $start->format('Y-m-d'), 'ends_on' => $start->modify('+'.($s['days'] - 1).' days')->format('Y-m-d')]);
            $this->db->prepare("UPDATE clinic_lead SET stage='won' WHERE id=?")->execute([$leadId]);
            $this->db->prepare('INSERT INTO clinic_lead_review(lead_id,actor,stage,note,trial_partner) VALUES (?,?,?,?,?)')
                ->execute([$leadId, $actor['identifier'], 'won', $s['days'].' günlük demo otomatik açıldı; aktivasyon bağlantısı (şifre + telefondan imzalı Kullanım Sözleşmesi) e-posta ve SMS ile gönderilir.', $created['id']]);
            $this->db->prepare('INSERT INTO demo_verification(lead_id,phone,code_hash,expires,attempts,sends,sent_at,partner_id) VALUES (?,?,?,?,0,1,?,?)')
                ->execute([$leadId, $phone, 'link', $now + 259200, $now, $created['id']]);
            $gift = (int)(new SmsProvider($this->db))->settings()['demoGift'];
            if ($gift > 0) (new AddonPackages($this->db))->add($created['id'], AddonPackages::VSMS, $gift, 'Demo hediyesi VetZimo SMS kredisi', 'demo-gift:'.$created['id'], $now, 'Otomatik demo');
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        $sent = $this->sendActivation($created, $origin, $contact, $gateway, $s['linePartner'], 'demo-link:'.$leadId, $now, (string)($lead['name'] ?? ''));
        $label = static fn(string $v) => ['sent' => 'gönderildi', 'failed' => 'hata', 'off' => 'gönderilemedi (kanal kapalı)'][$v] ?? $v;
        try {
            $this->db->prepare('UPDATE clinic_lead_review SET note=CONCAT(note,?) WHERE lead_id=? AND trial_partner=?')
                ->execute([' E-posta: '.$label($sent['mail']).' · SMS: '.$label($sent['sms']).'.', $leadId, $created['id']]);
        } catch (\Throwable) {}
        return ['auto' => true, 'phone' => self::mask($phone)] + $sent;
    }

    /**
     * Aktivasyon bağlantısını e-posta ve SMS ile aynı anda gönderir (otomatik demo ve yönetici onayı ortak).
     * @param array{link:string,name:string,phone:string,email:string} $created
     * @return array{mail:string,sms:string} mail: sent|failed|off · sms: sent|whatsapp|failed|off
     */
    public function sendActivation(array $created, string $origin, CenterContact $contact, PhoneGateway $gateway, string $linePartner, string $ref, int $now, string $person = ''): array
    {
        $url = rtrim($origin, '/').$created['link'];
        return $this->deliver($created['phone'], $created['email'], 'VetZimo demo hesabınız hazır · hesabınızı etkinleştirin',
            Center::welcomeText($created['name'] ?: 'Değerli bayimiz', $created['phone'], $url),
            self::activationSms($person, $url),
            $ref, $contact, $gateway, $linePartner, $now);
    }

    /**
     * Aktivasyon SMS'i (otomatik demo + yönetici onayı ortak). Spam süzgeci kuralları: gönderen adı başta, alıcıya adıyla
     * hitap, Türkçe karakterler korunur (sade harfli "hazir/etkinlestirin" yazımı spam işaretidir), aciliyet/komut dili yok,
     * bağlantı kısa ve okunur (uzun rastgele bağlantı kuyrukta vetzimo.com/k/... biçimine çevrilir), "size ait değilse" notu.
     */
    /** Başvuru sahibinin adı (SMS'te hitap için; bulunamazsa boş). */
    public static function applicantName(PDO $db, string $leadId): string
    {
        try {
            $q = $db->prepare('SELECT name FROM clinic_lead WHERE id=?');
            $q->execute([$leadId]);
            return trim((string)($q->fetchColumn() ?: ''));
        } catch (\PDOException) { return ''; }
    }

    public static function activationSms(string $name, string $url): string
    {
        $name = trim((string)preg_replace('/\s+/u', ' ', $name));
        $hello = $name !== '' ? 'Sayın '.mb_substr($name, 0, 24, 'UTF-8').', ' : '';
        return 'VetZimo: '.$hello.'demo hesabınız hazır. Şifrenizi belirleyip hesabınızı açmak için: '.$url.' (3 gün geçerli). Başvuru size ait değilse dikkate almayınız.';
    }

    /**
     * Otomatik demo açılamadığında da başvuran boş kalmaz: kayıtlı hesabı varsa giriş bilgisi, yoksa "başvurunuz alındı,
     * onaylanınca aktivasyon bağlantısı gelecek" mesajı e-posta + SMS ile gider.
     * @return array{mail:string,sms:string,notice:string}
     */
    public function notifyApplicant(string $leadId, string $reason, CenterContact $contact, PhoneGateway $gateway, string $origin, int $now): array
    {
        $q = $this->db->prepare('SELECT name,clinic,email,phone FROM clinic_lead WHERE id=?');
        $q->execute([$leadId]);
        $l = $q->fetch(PDO::FETCH_ASSOC);
        if (!$l) return ['mail' => 'off', 'sms' => 'off', 'notice' => ''];
        $login = rtrim($origin, '/').'/app';
        $name = trim((string)$l['name']) ?: 'Değerli başvuru sahibi';
        if ($reason === 'existing') {
            $notice = 'existing';
            $subject = 'VetZimo · kayıtlı hesabınız bulunuyor';
            $mail = "Merhaba $name,\n\nDemo başvurunuzu aldık. Bu telefon numarası veya e-posta adresiyle açılmış bir VetZimo hesabınız zaten bulunuyor; ikinci bir demo hesabı açılmadı.\n\nGiriş: $login\nŞifrenizi hatırlamıyorsanız giriş ekranındaki \"Şifremi unuttum\" bağlantısıyla telefonunuza yeni şifre isteyebilirsiniz.\n\nBaşvuru numaranız: $leadId";
            $sms = 'VetZimo: Sayın '.mb_substr($name, 0, 24, 'UTF-8').', bu numarayla kayıtlı bir hesabınız olduğu için yeni demo açılmadı. Giriş: '.preg_replace('~^https?://~', '', $login).' (şifrenizi "Şifremi unuttum" ile yenileyebilirsiniz).';
        } else {
            $notice = 'review';
            $subject = 'VetZimo demo başvurunuz alındı';
            $mail = "Merhaba $name,\n\n".$l['clinic']." için demo başvurunuzu aldık. Başvurunuz incelendikten sonra hesabınızı etkinleştirme bağlantısı (şifre belirleme ve telefondan imzalanan kabul formu) bu e-posta adresine ve telefonunuza SMS ile gönderilecek.\n\nBaşvuru numaranız: $leadId";
            $sms = 'VetZimo: Sayın '.mb_substr($name, 0, 24, 'UTF-8').', demo başvurunuz alındı. Onaylandığında hesap açma bağlantınız SMS ile gönderilecek. Başvuru no: '.substr($leadId, 0, 8);
        }
        return $this->deliver((string)$l['phone'], (string)$l['email'], $subject, $mail, $sms, 'demo-note:'.$leadId, $contact, $gateway, $this->settings()['linePartner'], $now) + ['notice' => $notice];
    }

    /** E-posta + SMS (merkez SMS yolu: yönetici uyarılarıyla aynı hat; yoksa demo hattı; o da yoksa WhatsApp). */
    private function deliver(string $phone, string $email, string $subject, string $mailText, string $smsText, string $ref, CenterContact $contact, PhoneGateway $gateway, string $linePartner, int $now): array
    {
        $out = ['mail' => 'off', 'sms' => 'off'];
        try { $out['mail'] = $contact->mail($email, $subject, $mailText) ? 'sent' : 'off'; }
        catch (\Throwable $e) { $out['mail'] = 'failed'; error_log('VetZimo demo applicant mail: '.get_class($e)); }
        if (DealerLogin::normalizePhone($phone) === '') return $out;
        try {
            if ($contact->send($phone, $smsText, $ref.':'.$now, $now, ['sms'])) return ['sms' => 'sent'] + $out;
            $line = (new SmsProvider($this->db))->centerPartner('sms', $linePartner !== '' ? $linePartner : $this->centerLine());
            if ($line !== '') {
                $gateway->enqueue($line, 'sms', $phone, SmsCompliance::clean($smsText), 'center', 'sms:'.$ref.':'.$now, 0, $now, $now + 259200, 'Otomatik demo');
                return ['sms' => 'sent'] + $out;
            }
            if ($contact->send($phone, $smsText, $ref.':'.$now, $now, ['whatsapp'])) return ['sms' => 'whatsapp'] + $out;
        } catch (\Throwable $e) { $out['sms'] = 'failed'; error_log('VetZimo demo applicant sms: '.get_class($e).' '.$e->getMessage()); }
        return $out;
    }

    public static function mask(string $phone): string
    {
        $d = preg_replace('/\D/', '', $phone) ?? '';
        return '0'.substr($d, -10, 3).' *** ** '.substr($d, -2);
    }

    /**
     * Kod + imzalı sözleşme → bayi hesabı, sözleşme kaydı ve demo dönemi tek işlemde açılır.
     * Dönen bağlantı şifre belirleme sayfasıdır (sözleşme imzalı olduğundan tekrar sorulmaz).
     */
    public function verify(object $body, Center $center, Commerce $commerce, string $ip, string $agent, int $now): array
    {
        $lead = is_string($body->reference ?? null) ? $body->reference : '';
        $code = is_string($body->code ?? null) ? preg_replace('/\D/', '', $body->code) : '';
        if (!preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $lead) || strlen((string)$code) !== 6) throw new RuntimeException('Doğrulama kodunu kontrol edin.', 422);
        $s = $this->settings();
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT * FROM demo_verification WHERE lead_id=? FOR UPDATE');
            $q->execute([$lead]);
            $v = $q->fetch(PDO::FETCH_ASSOC);
            if (!$v) throw new RuntimeException('Doğrulama bulunamadı. Başvuruyu yeniden gönderin.', 404);
            if ($v['verified_at'] !== null) throw new RuntimeException('Bu başvuru için demo zaten açıldı.', 409);
            if ((int)$v['attempts'] >= self::MAX_ATTEMPTS) throw new RuntimeException('Çok fazla hatalı deneme. Yeni kod isteyin.', 429);
            if ((int)$v['expires'] < $now) throw new RuntimeException('Kodun süresi doldu. Yeni kod isteyin.', 410);
            if (!hash_equals((string)$v['code_hash'], $this->code($lead, (string)$code))) {
                $this->db->prepare('UPDATE demo_verification SET attempts=attempts+1 WHERE lead_id=?')->execute([$lead]);
                $this->db->commit();
                throw new RuntimeException('Doğrulama kodu hatalı.', 422);
            }
            $l = $this->db->prepare('SELECT * FROM clinic_lead WHERE id=? FOR UPDATE');
            $l->execute([$lead]);
            $row = $l->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['stage'] === 'lost') throw new RuntimeException('Başvuru bulunamadı.', 404);
            $prior = $this->db->prepare('SELECT 1 FROM clinic_lead_review WHERE lead_id=? AND trial_partner IS NOT NULL LIMIT 1');
            $prior->execute([$lead]);
            if ($prior->fetchColumn()) throw new RuntimeException('Bu başvuru için demo zaten açıldı.', 409);
            $actor = ['account_id' => 'otomatik-demo', 'identifier' => 'Otomatik demo (telefon + imza)'];
            $created = $center->create($actor, (object)['name' => $row['clinic'], 'phone' => $row['phone'], 'email' => $row['email']], $now, false);
            $m = $this->db->prepare("SELECT account_id FROM identity_membership WHERE partner_id=? AND role='dealer' LIMIT 1");
            $m->execute([$created['id']]);
            $account = (string)$m->fetchColumn();
            (new DealerAgreement($this->db))->sign($created['id'], $account, $body->agreement ?? null, $ip, $agent, $now);
            // Telefon kodla doğrulandı: hesap telefonu doğrulanmış sayılır.
            $this->db->prepare('UPDATE identity_account SET verified_at=? WHERE id=? AND (verified_at IS NULL OR verified_at=0)')->execute([$now, $account]);
            $plan = $s['plan'] !== '' && isset($commerce->catalog()[$s['plan']]) ? $s['plan'] : ($row['plan_id'] !== '' ? $row['plan_id'] : (string)array_key_first($commerce->publishedCatalog()));
            $start = new \DateTimeImmutable('@'.$now);
            $start = $start->setTimezone(new \DateTimeZone('Europe/Istanbul'))->setTime(0, 0);
            $commerce->assign((object)['partnerId' => $created['id'], 'plan' => $plan, 'kind' => 'trial',
                'starts_on' => $start->format('Y-m-d'), 'ends_on' => $start->modify('+'.($s['days'] - 1).' days')->format('Y-m-d')]);
            $this->db->prepare("UPDATE clinic_lead SET stage='won' WHERE id=?")->execute([$lead]);
            $this->db->prepare('INSERT INTO clinic_lead_review(lead_id,actor,stage,note,trial_partner) VALUES (?,?,?,?,?)')
                ->execute([$lead, $actor['identifier'], 'won', 'Telefon kodla doğrulandı, Kullanım Sözleşmesi telefondan imzalandı; '.$s['days'].' günlük demo otomatik açıldı.', $created['id']]);
            $this->db->prepare('UPDATE demo_verification SET verified_at=?,partner_id=? WHERE lead_id=?')->execute([$now, $created['id'], $lead]);
            // Yönetimde tanımlıysa yeni demoya hediye VetZimo SMS kredisi (bir kez).
            $gift = (int)(new SmsProvider($this->db))->settings()['demoGift'];
            if ($gift > 0) (new AddonPackages($this->db))->add($created['id'], AddonPackages::VSMS, $gift, 'Demo hediyesi VetZimo SMS kredisi', 'demo-gift:'.$created['id'], $now, 'Otomatik demo');
            $this->db->commit();
            return ['activation' => $created['link'], 'days' => $s['days'], 'clinic' => $row['clinic'], 'email' => $row['email']];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
