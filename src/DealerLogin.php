<?php
declare(strict_types=1);

namespace VetNet\Cpanel;
require_once __DIR__.'/AppUsage.php';

require_once __DIR__.'/AppHub.php';
require_once __DIR__.'/SessionRepository.php';
use PDO;
use RuntimeException;

final class DealerLogin
{
    private const WINDOW_SECONDS = 900;
    private const MAX_ATTEMPTS = 10;
    // Aynı klinikte tüm telefon, tablet ve bilgisayarlar çoğu zaman tek internet adresinden (aynı Wi-Fi) çıkar:
    // adres sınırı yalnız hatalı denemeleri sayar ve hesap sınırından geniştir.
    private const MAX_ADDRESS_ATTEMPTS = 30;
    private const SESSION_SECONDS = 86400; // 24 saat

    public function __construct(private readonly PDO $database, private readonly string $rateSecret)
    {
        if (strlen($rateSecret) < 32) {
            throw new \InvalidArgumentException('A random login rate secret is required.');
        }
    }

    /** @return array{token: string, device: string, age: int}|null */
    public function signIn(string $phone, string $password, string $address, int $now, ?string $bookingPartner=null, ?TeamTotp $totp=null, string $otp=''): ?array
    {
        // Sayaçlar her denemede ayrılır; doğru şifreyle yapılan giriş iade edilir (başarılı girişler sınıra sayılmaz).
        // Eskiden başarılı girişler de sayılıyordu: aynı Wi-Fi'daki birkaç cihaz ve uygulama girişinden sonra diğer
        // cihazlar (telefon, tablet, iOS/Android uygulaması) "Çok fazla giriş denemesi" alıyordu.
        $this->reserveAttempt($address, $now, self::MAX_ADDRESS_ATTEMPTS);
        $identifier = self::normalizePhone($phone);
        if ($identifier !== '') $this->reserveAttempt('account:'.$identifier,$now);
        if ($identifier === '' || strlen($password) > 512) {
            return null;
        }

        $query = $this->database->prepare(
            "SELECT a.id,a.password_hash,a.version,a.identifier,m.id AS membership_id,m.role,m.branch_id,m.customer_id,m.partner_id,m.modules
             FROM identity_account a JOIN identity_membership m ON m.account_id=a.id
             JOIN partner_account p ON p.id=m.partner_id
             WHERE a.kind='phone' AND a.identifier=? AND a.blocked=0
               AND m.status='active' AND p.active=1
             ORDER BY (m.role='customer' AND m.partner_id <=> ?) DESC,FIELD(m.role,'dealer','branch','staff','customer'),m.id"
        );
        $query->execute([$identifier,$bookingPartner]);
        $accounts = $query->fetchAll();
        $dummy = '$argon2id$v=19$m=19456,t=2,p=1$dmV0bmV0LWR1bW15LXNhbHQ$2kJt5TvTYj2TjRtwCXNTSep3hx6JPELnITrpTXQsiGA';
        // All memberships of this identifier resolve to the same identity account.
        if (!$accounts) $this->closedNotice($identifier, $password);
        if (!password_verify($password, $accounts[0]['password_hash'] ?? $dummy) || !$accounts) return null;
        $workspaces = new WorkspaceRepository($this->database);
        // Birden çok klinikte (veya aynı klinikte birden çok rolde) hesabı olan kişi: geçerli tüm üyelikler toplanır.
        $valid = [];
        foreach ($accounts as $candidate) {
            if ($candidate['role']!=='dealer') {
                $workspace='partner:'.$candidate['partner_id'];
                // Hasta sahibinde yalnız kendi müşteri kaydı okunur (büyük klinikte tüm alan yüklenmez).
                $state=$candidate['role']==='customer' ?
                    ((($slice=(new ClinicRecords($this->database))->slice($workspace,['clients'=>[(string)$candidate['customer_id']]])) && $slice->clients)
                        ? $slice : $workspaces->load($workspace)['state']) :
                    (object)['branches'=>$workspaces->branches($workspace)];
                if (!ClinicAccess::valid($candidate,$state)) continue;
            }
            $valid[] = $candidate;
        }
        if (!$valid) return null;
        // Seçim sırası: web sitesinden randevu için gelen hasta sahibi o kliniğe; yoksa kişinin kaydettiği varsayılan
        // klinik; yoksa ilk üyelik ve (birden fazla üyelik varsa) giriş sonrası klinik seçme ekranı.
        $account = $valid[0];
        $choose = count($valid) > 1;
        if ($bookingPartner !== null && $account['role'] === 'customer' && $account['partner_id'] === $bookingPartner) $choose = false;
        elseif ($choose && ($default = self::defaultMembership($this->database, (string)$account['id'])) !== null) {
            foreach ($valid as $candidate) if ($candidate['membership_id'] === $default) { $account = $candidate; $choose = false; break; }
        }
        // Ekip hesabında iki adımlı doğrulama açıksa ikinci adım olmadan oturum açılmaz.
        if ($totp && !$totp->pass($account['id'], $otp, $now)) {
            // Şifre doğru, yalnız kod isteniyor: ilk adım deneme sayılmaz; hatalı kod sayılır.
            if (trim($otp) === '') $this->releaseAttempts($address, $identifier, $now);
            return ['otpRequired' => true, 'otpInvalid' => trim($otp) !== ''];
        }

        $token = bin2hex(random_bytes(32));
        $device = bin2hex(random_bytes(32));
        $insert = $this->database->prepare(
            "INSERT INTO identity_session
             (token_hash,device_hash,account_id,account_version,membership_id,created,touched,expires,reauth_at,app,restore_hash)
             SELECT ?,?,a.id,a.version,m.id,?,?,?,?,?,?
             FROM identity_account a JOIN identity_membership m ON m.account_id=a.id
             JOIN partner_account p ON p.id=m.partner_id
             WHERE a.id=? AND a.version=? AND a.blocked=0 AND m.id=?
               AND m.status='active' AND p.active=1"
        );
        // Uygulamadan (telefon, tablet, masaüstü) yapılan giriş cihazda kalıcıdır; tarayıcıda 24 saat.
        $age = SessionRepository::isAppClient() ? SessionRepository::APP_LIFETIME : self::SESSION_SECONDS;
        // Uygulamaya ayrıca tek kullanımlık "oturumu geri yükle" anahtarı verilir: işletim sistemi (özellikle iOS) uygulama
        // kapatılınca çerezi kaybederse uygulama bu anahtarla şifre sormadan oturumu yeniler.
        $restore = $age === self::SESSION_SECONDS ? null : bin2hex(random_bytes(32));
        $args = [
            self::hashToken($token), self::hashToken($device), $now, $now,
            $now + $age, $now, $restore === null ? 0 : 1, $restore === null ? null : self::hashToken($restore),
            $account['id'], $account['version'], $account['membership_id'],
        ];
        try {
            $insert->execute($args);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) !== 1054) throw $e;
            SessionRepository::ensureAppColumn($this->database);
            $insert->execute($args);
        }
        if ($insert->rowCount() !== 1) {
            return null;
        }
        $this->releaseAttempts($address, $identifier, $now);
        (new AppHub($this->database))->securityLogin($account['id'],$account['membership_id'],$account['role'],(string)($_SERVER['HTTP_USER_AGENT'] ?? ''),$now);
        AppUsage::record($this->database,(string)$account['membership_id'],(string)($_SERVER['HTTP_USER_AGENT'] ?? ''),$now,true);

        return ['token' => $token, 'device' => $device, 'age' => $age, 'restore' => $restore, 'partner_id'=>$account['partner_id'],
            'destination'=>$choose ? '/app?kurum=1' : ($account['role']==='customer'?'/hasta-sahibi':'/clinic')];
    }

    /** Kişinin "açılışta sormadan aç" dediği üyelik (tablo ilk kayıtta kurulur; yoksa null). */
    public static function defaultMembership(PDO $db, string $accountId): ?string
    {
        try {
            $q = $db->prepare('SELECT membership_id FROM identity_default_membership WHERE account_id=?');
            $q->execute([$accountId]);
            $id = $q->fetchColumn();
            return is_string($id) ? $id : null;
        } catch (\PDOException) { return null; }
    }

    /** Varsayılan kliniği kaydeder ($membership null ise kaldırır). Hesap başına tek satır. */
    public static function setDefaultMembership(PDO $db, string $accountId, ?string $membership, int $now): void
    {
        $run = static function () use ($db, $accountId, $membership, $now): void {
            if ($membership === null) { $db->prepare('DELETE FROM identity_default_membership WHERE account_id=?')->execute([$accountId]); return; }
            $db->prepare('INSERT INTO identity_default_membership(account_id,membership_id,updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE membership_id=VALUES(membership_id),updated_at=VALUES(updated_at)')
                ->execute([$accountId, $membership, $now]);
        };
        try { $run(); }
        catch (\PDOException $e) {
            if ($e->getCode() !== '42S02') throw $e;
            $db->exec('CREATE TABLE IF NOT EXISTS identity_default_membership (account_id varchar(80) NOT NULL PRIMARY KEY, membership_id varchar(80) NOT NULL, updated_at int unsigned NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            $run();
        }
    }

    /**
     * Süresi bittiği için girişi kapatılan bayinin kullanıcısı doğru şifreyi girerse açıklayıcı mesaj görür
     * (şifre doğrulanmadan hiçbir bilgi verilmez). Veriler bitişten 30 gün sonra silinir.
     */
    private function closedNotice(string $identifier, string $password): void
    {
        try {
            $q = $this->database->prepare("SELECT a.password_hash,c.ends_on FROM identity_account a JOIN identity_membership m ON m.account_id=a.id
                JOIN partner_closure c ON c.partner_id=m.partner_id WHERE a.kind='phone' AND a.identifier=? AND a.blocked=0 AND m.status='active' ORDER BY c.ends_on DESC LIMIT 1");
            $q->execute([$identifier]);
            $row = $q->fetch();
        } catch (\PDOException) { return; }
        if (!$row || !password_verify($password, (string)$row['password_hash'])) return;
        $tz = new \DateTimeZone('Europe/Istanbul');
        $keep = (new \DateTimeImmutable((string)$row['ends_on'], $tz))->modify('+'.PartnerLifecycle::RETENTION_DAYS.' days');
        $months = ['Ocak','Şubat','Mart','Nisan','Mayıs','Haziran','Temmuz','Ağustos','Eylül','Ekim','Kasım','Aralık'];
        $date = $keep->format('j').' '.$months[(int)$keep->format('n')-1].' '.$keep->format('Y');
        throw new RuntimeException('Abonelik süreniz dolduğu için giriş kapatıldı. Verileriniz '.$date.' tarihine kadar güvenle saklanıyor; bu tarihten önce aboneliğinizi yenilerseniz her şey kaldığı yerden devam eder. Yenilemek için bizimle iletişime geçin.', 403);
    }

    public function changePassword(array $cookies, string $current, string $next, string $address, int $now): void
    {
        $this->reserveAttempt('password:' . $address, $now);
        if (strlen($next) < 12 || strlen($next) > 512 || strlen($current) > 512) {
            throw new RuntimeException('Yeni şifre en az 12 karakter olmalıdır.', 422);
        }
        $this->database->beginTransaction();
        try {
            $actor = (new SessionRepository($this->database))->resolve($cookies, $now, true);
            if (!in_array($actor['role'] ?? '',['dealer','branch','staff','customer'],true)) throw new RuntimeException('Oturum doğrulanamadı.', 403);
            $query = $this->database->prepare('SELECT password_hash FROM identity_account WHERE id=? FOR UPDATE');
            $query->execute([$actor['account_id']]);
            if (!password_verify($current, (string)$query->fetchColumn())) throw new RuntimeException('Mevcut şifre doğrulanamadı.', 403);
            $this->database->prepare('UPDATE identity_account SET password_hash=?,version=version+1 WHERE id=?')
                ->execute([password_hash($next,PASSWORD_ARGON2ID),$actor['account_id']]);
            $this->database->prepare('DELETE FROM identity_session WHERE account_id=?')->execute([$actor['account_id']]);
            $this->database->prepare('INSERT INTO clinic_audit(partner_id,account_id,action) VALUES (?,?,?)')
                ->execute([$actor['partner_id'],$actor['account_id'],'password.changed']);
            $this->database->commit();
        } catch (\Throwable $error) {
            $this->database->rollBack();
            throw $error;
        }
    }

    /** Açık uygulama oturumuna (güncellemeden önce girilmiş olabilir) geri yükleme anahtarı verir; yeni anahtar eskisini geçersiz kılar. */
    public function issueRestore(string $token, string $device, int $now): ?string
    {
        if (!SessionRepository::isAppClient() || !preg_match('/\A[a-f0-9]{64}\z/', $token) || !preg_match('/\A[a-f0-9]{64}\z/', $device)) return null;
        $restore = bin2hex(random_bytes(32));
        $sql = 'UPDATE identity_session s JOIN identity_account a ON a.id=s.account_id SET s.restore_hash=?
            WHERE s.token_hash=? AND s.device_hash=? AND s.app=1 AND s.expires>? AND a.kind=\'phone\'';
        $args = [self::hashToken($restore), self::hashToken($token), self::hashToken($device), $now];
        try { $q = $this->database->prepare($sql); $q->execute($args); }
        catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) !== 1054) throw $e;
            SessionRepository::ensureAppColumn($this->database);
            $q = $this->database->prepare($sql); $q->execute($args);
        }
        return $q->rowCount() === 1 ? $restore : null;
    }

    /**
     * Çerezi kaybolan uygulama oturumunu geri yükleme anahtarıyla yeniler: anahtar tek kullanımlıktır (eş zamanlı iki istekten
     * yalnız biri kazanır), eski oturum silinip aynı hesap/üyelik için yeni oturum ve yeni anahtar verilir. Çıkış, şifre
     * değişikliği, hesabın engellenmesi/kapatılması ya da üyeliğin pasifleşmesi anahtarı da geçersiz kılar.
     */
    public function restore(string $restore, string $address, int $now): ?array
    {
        if (!SessionRepository::isAppClient() || !preg_match('/\A[a-f0-9]{64}\z/', $restore)) return null;
        $this->reserveAttempt($address, $now, self::MAX_ADDRESS_ATTEMPTS);
        $this->database->beginTransaction();
        try {
            $q = $this->database->prepare("SELECT s.token_hash,s.device_hash,s.account_id,s.account_version,s.membership_id,s.created,s.reauth_at,m.role
                FROM identity_session s JOIN identity_account a ON a.id=s.account_id
                JOIN identity_membership m ON m.id=s.membership_id AND m.account_id=a.id JOIN partner_account p ON p.id=m.partner_id
                WHERE s.restore_hash=? AND s.app=1 AND s.expires>? AND a.kind='phone' AND a.blocked=0 AND a.version=s.account_version
                  AND m.status='active' AND p.active=1 FOR UPDATE");
            try { $q->execute([self::hashToken($restore), $now]); }
            catch (\PDOException $e) { if (($e->errorInfo[1] ?? 0) !== 1054) throw $e; $this->database->rollBack(); return null; }
            $old = $q->fetch();
            $del = $old ? $this->database->prepare('DELETE FROM identity_session WHERE token_hash=? AND restore_hash=?') : null;
            if (!$old || !$del->execute([$old['token_hash'], self::hashToken($restore)]) || $del->rowCount() !== 1) { $this->database->rollBack(); return null; }
            $token = bin2hex(random_bytes(32)); $device = bin2hex(random_bytes(32)); $next = bin2hex(random_bytes(32));
            $this->database->prepare('INSERT INTO identity_session(token_hash,device_hash,account_id,account_version,membership_id,created,touched,expires,reauth_at,app,restore_hash)
                VALUES (?,?,?,?,?,?,?,?,?,1,?)')->execute([self::hashToken($token), self::hashToken($device), $old['account_id'], $old['account_version'],
                $old['membership_id'], $old['created'], $now, $now + SessionRepository::APP_LIFETIME, $old['reauth_at'], self::hashToken($next)]);
            // Bildirim kaydı yeni oturum cihazına taşınır (bildirimler kesilmez).
            $this->database->prepare('UPDATE app_device SET session_device=? WHERE session_device=?')->execute([self::hashToken($device), $old['device_hash']]);
            $this->database->commit();
        } catch (\Throwable $e) {
            if ($this->database->inTransaction()) $this->database->rollBack();
            throw $e;
        }
        $this->release($address, $now);
        return ['token' => $token, 'device' => $device, 'restore' => $next, 'age' => SessionRepository::APP_LIFETIME,
            'destination' => $old['role'] === 'customer' ? '/hasta-sahibi' : '/clinic'];
    }

    public function signOut(string $token, string $device): void
    {
        // Çıkış yapılan cihaza artık bildirim gönderilmez.
        (new AppHub($this->database))->forgetSession(self::hashToken($device));
        $query = $this->database->prepare('DELETE FROM identity_session WHERE token_hash=? AND device_hash=?');
        $query->execute([self::hashToken($token), self::hashToken($device)]);
    }

    public static function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/[\s()+-]/', '', $phone);
        $phone = preg_replace('/^(?:0090|090|90|0)(?=5[0-9]{9}$)/D', '', $phone);
        return preg_match('/\A5[0-9]{9}\z/', $phone) === 1 ? '+90' . $phone : '';
    }

    private static function hashToken(string $token): string
    {
        return base64_encode(hash('sha256', $token, true));
    }

    public function throttle(string $key,int $now): void { $this->reserveAttempt($key,$now); }
    /** Başarılı girişte bu girişin ayırdığı sayaçları geri verir. */
    public function release(string $key,int $now): void
    {
        $this->database->prepare('UPDATE identity_login_window SET attempts=GREATEST(attempts-1,0) WHERE address_hash=? AND window_start=?')
            ->execute([hash_hmac('sha256', $key, $this->rateSecret, true), intdiv($now, self::WINDOW_SECONDS) * self::WINDOW_SECONDS]);
    }
    private function releaseAttempts(string $address, string $identifier, int $now): void
    {
        $this->release($address, $now);
        if ($identifier !== '') $this->release('account:'.$identifier, $now);
    }
    private function reserveAttempt(string $address, int $now, int $max = self::MAX_ATTEMPTS): void
    {
        $key = hash_hmac('sha256', $address, $this->rateSecret, true);
        $window = intdiv($now, self::WINDOW_SECONDS) * self::WINDOW_SECONDS;
        $this->database->beginTransaction();
        try {
            $add = $this->database->prepare(
                'INSERT INTO identity_login_window (address_hash,window_start,attempts) VALUES (?,?,0)
                 ON DUPLICATE KEY UPDATE address_hash=address_hash'
            );
            $add->execute([$key, $window]);
            $read = $this->database->prepare(
                'SELECT window_start,attempts FROM identity_login_window WHERE address_hash=? FOR UPDATE'
            );
            $read->execute([$key]);
            $row = $read->fetch();
            $attempts = (int) $row['window_start'] === $window ? (int) $row['attempts'] : 0;
            if ($attempts >= $max) {
                throw new RuntimeException('Çok fazla giriş denemesi. Daha sonra tekrar deneyin.', 429);
            }
            $write = $this->database->prepare(
                'UPDATE identity_login_window SET window_start=?,attempts=? WHERE address_hash=?'
            );
            $write->execute([$window, $attempts + 1, $key]);
            $this->database->commit();
        } catch (\Throwable $error) {
            $this->database->rollBack();
            throw $error;
        }
    }
}
