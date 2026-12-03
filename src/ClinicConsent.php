<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Dijital onam formları.
 * - Klinik (yetkili personel) hasta ve sahibi için bir onam metni hazırlar; metin SHA-256 ile mühürlenir.
 * - Hasta sahibi kendi portalında okuyup el imzasıyla onaylar ya da reddeder; klinikte aynı cihazda da imzalanabilir.
 * - İmzalanan ya da reddedilen form değiştirilemez; yalnızca bekleyen form iptal edilebilir.
 */
final class ClinicConsent
{
    private const TYPES = ['surgery', 'stay', 'exam', 'general'];
    private const LIST_FIELDS = 'id,branch_id,customer_id,patient_id,record_type,record_id,title,body_hash,status,created_by,created_at,decided_at,signer_name,signer_channel,note';

    public const LINK_TTL = 259200; // SMS / e-posta ile gönderilen imza bağlantısı 72 saat geçerli
    public const METHODS = ['portal', 'sms', 'whatsapp', 'email', 'clinic', 'in-person'];

    public function __construct(private readonly PDO $db, private readonly string $origin = '', private readonly string $encryptionKey = '') {}

    /** Tek kullanımlık imza bağlantıları tablosu (yoksa ilk kullanımda kurulur; ayrıca SQL çalıştırmak gerekmez). */
    private function linkTable(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_consent_link (
            token_hash char(64) CHARACTER SET ascii NOT NULL,
            consent_id char(32) CHARACTER SET ascii NOT NULL,
            partner_id varchar(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            method varchar(10) CHARACTER SET ascii NOT NULL,
            target varchar(160) NOT NULL DEFAULT '',
            expires_at int unsigned NOT NULL,
            created_at int unsigned NOT NULL,
            PRIMARY KEY (token_hash),
            KEY clinic_consent_link_consent (consent_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    /** Sahipsiz hayvan formlarında imzalayacak kişinin (hayvanı getiren) iletişim bilgisi; tablo ilk kullanımda kurulur. */
    private function contactTable(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_consent_contact (
            consent_id char(32) CHARACTER SET ascii NOT NULL,
            partner_id varchar(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            name varchar(120) NOT NULL,
            phone varchar(40) NOT NULL DEFAULT '',
            email varchar(160) NOT NULL DEFAULT '',
            PRIMARY KEY (consent_id),
            KEY clinic_consent_contact_partner (partner_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    /** @return array<string,array{name:string,phone:string,email:string}> */
    private function contacts(string $partner, array $ids): array
    {
        $ids = array_values(array_filter($ids, static fn($id) => is_string($id) && preg_match('/\A[0-9a-f]{32}\z/', $id)));
        if (!$ids) return [];
        try {
            $q = $this->db->prepare('SELECT consent_id,name,phone,email FROM clinic_consent_contact WHERE partner_id=? AND consent_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $q->execute([$partner, ...$ids]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '42S02') return [];
            throw $e;
        }
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['consent_id']] = ['name' => $r['name'], 'phone' => $r['phone'], 'email' => $r['email']];
        return $out;
    }

    /** Antet: klinik logosu, adı, adresi, telefonu + formun şubesi ve diğer şubeler (adres/telefon). */
    private function letterhead(string $partner, string $branchId, ?object $state = null): array
    {
        $head = (new ClinicLegal($this->db, $this->origin))->letterhead($partner);
        try {
            $state ??= (new ClinicRecords($this->db))->slice('partner:' . $partner, [])
                ?? (new WorkspaceRepository($this->db))->load('partner:' . $partner)['state'];
        } catch (\Throwable) { $state = null; }
        $branches = [];
        foreach ($state->branches ?? [] as $b) {
            if (($b->status ?? '') === 'Pasif' || !is_string($b->id ?? null)) continue;
            $branches[] = ['id' => $b->id, 'name' => (string)($b->name ?? ''), 'city' => (string)($b->city ?? ''), 'phone' => (string)($b->phone ?? ''), 'address' => (string)($b->address ?? '')];
        }
        $head['branch'] = null;
        foreach ($branches as $b) if ($b['id'] === $branchId) $head['branch'] = $b;
        $head['branches'] = count($branches) > 1 ? array_slice($branches, 0, 12) : [];
        if ($head['phone'] === '' && $head['branch']) $head['phone'] = $head['branch']['phone'];
        return $head;
    }

    private static function id(mixed $value, string $message = 'Kayıt bilgisi geçersiz.'): string
    {
        if (!is_string($value) || !preg_match('~\A[A-Za-z0-9_-]{1,80}\z~', $value)) throw new RuntimeException($message, 422);
        return $value;
    }

    private static function text(mixed $value, int $max, string $message, bool $multiline = false): string
    {
        if (!is_string($value)) throw new RuntimeException($message, 422);
        $value = str_replace("\r\n", "\n", trim($value));
        $pattern = $multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
        if ($value === '' || mb_strlen($value, 'UTF-8') > $max || preg_match($pattern, $value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new RuntimeException($message, 422);
        }
        return $value;
    }

    public static function hash(string $title, string $body): string
    {
        return hash('sha256', $title . "\n" . $body);
    }

    private function state(array $actor, array $wanted): object
    {
        $records = new ClinicRecords($this->db);
        $state = $records->slice('partner:' . $actor['partner_id'], $wanted)
            ?? (new WorkspaceRepository($this->db))->load('partner:' . $actor['partner_id'])['state'];
        if (!ClinicAccess::valid($actor, $state)) throw new RuntimeException('Klinik erişimi doğrulanamadı.', 403);
        return $state;
    }

    /** Personelin veri şubesi; ana hesap için null (tüm şubeler). */
    private static function dataBranch(object $state, array $actor): ?string
    {
        if ($actor['role'] === 'dealer') return null;
        $branch = ClinicAccess::branch($state, $actor['branch_id']);
        if (!$branch) throw new RuntimeException('Şube doğrulanamadı.', 403);
        return ($branch->sharedWith ?? '') ?: $branch->id;
    }

    private function clinic(array $actor, bool $write): void
    {
        if (!in_array($actor['role'], ['dealer', 'branch', 'staff'], true) || !ClinicAccess::allowed($actor, 'patients', $write)) {
            throw new RuntimeException('Onam formları için hasta yetkisi gerekli.', 403);
        }
    }

    private function row(string $partner, string $id, bool $lock = false): array
    {
        $q = $this->db->prepare('SELECT * FROM clinic_consent WHERE partner_id=? AND id=?' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([$partner, $id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Onam formu bulunamadı.', 404);
        return $row;
    }

    private static function out(array $row, bool $full): array
    {
        $out = [
            'id' => $row['id'], 'branch' => $row['branch_id'], 'customer' => $row['customer_id'], 'patient' => $row['patient_id'],
            'recordType' => $row['record_type'], 'recordId' => $row['record_id'], 'title' => $row['title'], 'hash' => $row['body_hash'],
            'status' => $row['status'], 'createdBy' => $row['created_by'], 'createdAt' => (int)$row['created_at'],
            'decidedAt' => $row['decided_at'] === null ? null : (int)$row['decided_at'], 'signerName' => $row['signer_name'],
            'channel' => $row['signer_channel'], 'note' => $row['note'],
        ];
        if ($full) {
            $out['body'] = $row['body'];
            $out['signature'] = $row['signature'] ?? '';
            $out['intact'] = hash_equals($row['body_hash'], self::hash($row['title'], $row['body']));
            $out['signerIp'] = $row['signer_ip'];
        }
        return $out;
    }

    private function visibleRow(array $actor, string $id, bool $lock = false): array
    {
        $row = $this->row($actor['partner_id'], $id, $lock);
        $state = $this->state($actor, []);
        $branch = self::dataBranch($state, $actor);
        if ($branch !== null && $row['branch_id'] !== $branch) throw new RuntimeException('Onam formu bulunamadı.', 404);
        return $row;
    }

    // ---------------- Klinik tarafı ----------------

    public function list(array $actor, array $query): array
    {
        $this->clinic($actor, false);
        $state = $this->state($actor, []);
        $branch = self::dataBranch($state, $actor);
        $where = ['partner_id=?'];
        $args = [$actor['partner_id']];
        if ($branch !== null) { $where[] = 'branch_id=?'; $args[] = $branch; }
        foreach (['patient' => 'patient_id', 'customer' => 'customer_id'] as $key => $column) {
            if (isset($query[$key]) && $query[$key] !== '') { $where[] = "$column=?"; $args[] = self::id($query[$key]); }
        }
        if (isset($query['record']) && $query['record'] !== '') {
            $where[] = 'record_id=?';
            $args[] = self::id($query['record']);
        }
        if (isset($query['status']) && in_array($query['status'], ['pending', 'signed', 'declined', 'cancelled'], true)) {
            $where[] = 'status=?';
            $args[] = $query['status'];
        }
        $q = $this->db->prepare('SELECT ' . self::LIST_FIELDS . ' FROM clinic_consent WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at DESC, id LIMIT 200');
        $q->execute($args);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $contacts = $this->contacts($actor['partner_id'], array_map(static fn($r) => $r['customer_id'] === '' ? $r['id'] : '', $rows));
        return ['items' => array_map(static function ($row) use ($contacts) {
            $out = self::out($row, false);
            if (isset($contacts[$row['id']])) { $out['stray'] = true; $out['contact'] = $contacts[$row['id']]['name']; }
            return $out;
        }, $rows)];
    }

    public function get(array $actor, string $id): array
    {
        if ($actor['role'] === 'customer') return $this->ownerGet($actor, $id);
        $this->clinic($actor, false);
        return $this->withExtras(self::out($this->visibleRow($actor, self::id($id)), true), $actor['partner_id']);
    }

    private function withExtras(array $out, string $partner): array
    {
        $out['letterhead'] = $this->letterhead($partner, (string)$out['branch']);
        if ($out['decidedAt'] !== null) {
            $device = (new SignDevice($this->db))->get('consent', (string)$out['id'], $partner);
            if ($device) $out['device'] = $device;
        }
        if ($out['customer'] === '') {
            $c = $this->contacts($partner, [$out['id']])[$out['id']] ?? null;
            if ($c) { $out['stray'] = true; $out['contact'] = $c; }
        }
        return $out;
    }

    public function create(array $actor, object $input, int $now): array
    {
        $this->clinic($actor, true);
        // Sahipsiz hayvan: kayıtlı sahip yok; formu hayvanı getiren / sorumluluğu üstlenen kişi imzalar.
        $stray = ($input->stray ?? false) === true;
        $patientId = $stray && ($input->patient ?? '') === '' ? '' : self::id($input->patient ?? null, 'Hasta seçin.');
        $type = $input->recordType ?? 'general';
        if (!is_string($type) || !in_array($type, self::TYPES, true)) throw new RuntimeException('Onam türü geçersiz.', 422);
        $recordId = ($input->recordId ?? '') === '' ? '' : self::id($input->recordId);
        $title = self::text($input->title ?? null, 200, 'Onam başlığını girin.');
        $body = self::text($input->body ?? null, 20000, 'Onam metnini girin (en çok 20.000 karakter).', true);
        $state = $this->state($actor, $patientId === '' ? [] : ['patients' => [$patientId]]);
        $branch = self::dataBranch($state, $actor);
        $patient = null;
        if ($patientId !== '') {
            $patient = $state->patients[0] ?? null;
            if (!$patient || ($branch !== null && $patient->branch !== $branch)) throw new RuntimeException('Hasta bulunamadı.', 404);
        }
        $branchId = (string)($patient->branch ?? $branch ?? (ClinicAccess::branch($state, (string)($actor['branch_id'] ?? ''))->id ?? ($state->branches[0]->id ?? '')));
        if ($branchId === '') throw new RuntimeException('Şube doğrulanamadı.', 403);
        $method = $input->method ?? 'portal';
        if (!is_string($method) || !in_array($method, self::METHODS, true)) $method = 'portal';
        $owner = '';
        $contact = null;
        if ($stray) {
            $c = $input->contact ?? null;
            if (!is_object($c)) throw new RuntimeException('Hayvanı getiren kişinin bilgilerini girin.', 422);
            $name = self::text($c->name ?? null, 120, 'Hayvanı getiren kişinin adını ve soyadını yazın.');
            if (mb_strlen($name, 'UTF-8') < 3) throw new RuntimeException('Hayvanı getiren kişinin adını ve soyadını yazın.', 422);
            $phone = DealerLogin::normalizePhone(is_string($c->phone ?? null) ? $c->phone : '');
            if ($phone === '') throw new RuntimeException('Hayvanı getiren kişinin geçerli bir cep telefonu yok.', 422);
            $email = is_string($c->email ?? null) ? trim($c->email) : '';
            if ($email !== '' && (strlen($email) > 160 || !filter_var($email, FILTER_VALIDATE_EMAIL))) throw new RuntimeException('E-posta adresi geçersiz.', 422);
            if ($method === 'portal') $method = 'sms';
            if ($method === 'email' && $email === '' && !filter_var(is_string($input->email ?? null) ? trim($input->email) : '', FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Hayvanı getiren kişinin e-posta adresini yazın.', 422);
            }
            $contact = ['name' => $name, 'phone' => $phone, 'email' => $email !== '' ? $email : (is_string($input->email ?? null) ? trim($input->email) : '')];
        } else {
            if (!$patient) throw new RuntimeException('Hasta seçin.', 422);
            $owner = (string)($patient->owner ?? '');
            if ($owner === '') throw new RuntimeException('Onam için hastanın sahibi kayıtlı olmalı. Sahipsiz hayvan için "Sahipsiz hayvan" seçeneğini işaretleyin.', 422);
            if (in_array($method, ['sms', 'whatsapp', 'email'], true)) {
                // Gönderim adresi yoksa form hiç oluşturulmadan uyarılır.
                $client = null;
                foreach ($this->state($actor, ['clients' => [$owner]])->clients ?? [] as $c) if (($c->id ?? '') === $owner) $client = $c;
                if ($method === 'email' && !filter_var(is_string($input->email ?? null) && $input->email !== '' ? trim($input->email) : (string)($client->email ?? ''), FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException('Hasta sahibinin geçerli bir e-posta adresi yok; adresi yazın.', 422);
                }
                if ($method !== 'email' && DealerLogin::normalizePhone((string)($client->phone ?? '')) === '') throw new RuntimeException('Hasta sahibinin geçerli bir cep telefonu yok.', 422);
            }
        }
        $id = bin2hex(random_bytes(16));
        $insert = fn() => $this->db->prepare('INSERT INTO clinic_consent_contact(consent_id,partner_id,name,phone,email) VALUES (?,?,?,?,?)')
            ->execute([$id, $actor['partner_id'], $contact['name'], $contact['phone'], mb_substr($contact['email'], 0, 160)]);
        if ($contact) $this->contactTable(); // CREATE TABLE işlem dışında çalışmalı
        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT INTO clinic_consent(id,partner_id,branch_id,customer_id,patient_id,record_type,record_id,title,body,body_hash,status,created_by,created_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id, $actor['partner_id'], $branchId, $owner, $patientId, $type, $recordId,
                $title, $body, self::hash($title, $body), 'pending', mb_substr((string)($actor['name'] ?? ''), 0, 120, 'UTF-8'), $now]);
            if ($contact) $insert();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        if ($owner !== '') (new DeliveryNotice($this->db))->add($actor['partner_id'], $branchId, $owner, 'shares', 'consent:' . $id,
            'İmzanızı bekleyen onam formu: ' . $title, '/hasta-sahibi?onam=' . $id);
        $this->audit($actor, 'consent.create', $id);
        $out = $this->withExtras(self::out($this->row($actor['partner_id'], $id), true), $actor['partner_id']);
        if (in_array($method, ['sms', 'whatsapp', 'email'], true)) $out['delivery'] = $this->sendLink($actor, $id, $method, $input, $now);
        return $out;
    }

    /** Bekleyen forma SMS / WhatsApp / e-posta ile hesapsız imza bağlantısı gönderir.
     *  Daha önce gönderilen bağlantılar 72 saat boyunca geçerli kalır (SMS + WhatsApp + e-posta birlikte gönderilebilir);
     *  form imzalanınca, reddedilince veya iptal edilince hepsi kapanır. Mesaj kuyruğa alınamazsa yalnız yeni bağlantı geri alınır. */
    public function sendLink(array $actor, string $id, string $method, object $input, int $now): array
    {
        $this->clinic($actor, true);
        if (!in_array($method, ['sms', 'whatsapp', 'email'], true)) throw new RuntimeException('Gönderim yöntemi geçersiz.', 422);
        $row = $this->visibleRow($actor, self::id($id));
        if ($row['status'] !== 'pending') throw new RuntimeException('Yalnızca imza bekleyen form gönderilebilir.', 409);
        $client = null;
        if ($row['customer_id'] === '') {
            $c = $this->contacts($actor['partner_id'], [$row['id']])[$row['id']] ?? null;
            if ($c) $client = (object)$c;
        } else {
            $state = $this->state($actor, ['clients' => [$row['customer_id']]]);
            foreach ($state->clients ?? [] as $c) if (($c->id ?? '') === $row['customer_id']) $client = $c;
        }
        if (!$client) throw new RuntimeException('Hasta sahibi bulunamadı.', 404);
        $clinic = (string)($this->db->query('SELECT name FROM partner_account WHERE id=' . $this->db->quote($actor['partner_id']))->fetchColumn() ?: 'Kliniğiniz');
        if ($method === 'email') {
            $target = is_string($input->email ?? null) && $input->email !== '' ? trim($input->email) : (string)($client->email ?? '');
            if (strlen($target) > 160 || !filter_var($target, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Hasta sahibinin geçerli bir e-posta adresi yok; adresi yazın.', 422);
        } else {
            $target = DealerLogin::normalizePhone((string)($client->phone ?? ''));
            if ($target === '') throw new RuntimeException('Hasta sahibinin geçerli bir cep telefonu yok.', 422);
        }
        $token = ClientPermit::shortToken();
        try { $this->storeLink($token, $row, $method, $target, $now); }
        catch (\PDOException $e) { if ($e->getCode() !== '42S02') throw $e; $this->linkTable(); $this->storeLink($token, $row, $method, $target, $now); }
        $full = rtrim($this->origin, '/') . '/k/' . $token;
        $short = preg_replace('~\Ahttps://~', '', $full);
        $text = $clinic . ': "' . $row['title'] . '" onam formunu okuyup imzalamanız için: ' . $short . ' (72 saat geçerli)';
        $result = ['method' => $method, 'url' => $full, 'status' => 'manual', 'share' => $text];
        if ($method === 'email') {
            try {
                (new Notifications($this->db, $this->encryptionKey))->send('smtp', $target, $clinic . ' · Onam formu imzanızı bekliyor',
                    "Sayın " . (($client->name ?? '') ?: 'hasta sahibimiz') . ",\n\n" . $row['title'] . " formunu okuyup imzalamak için bağlantıyı açın (72 saat geçerli):\n\n" . $full . "\n\n" . $clinic);
                $result['status'] = 'email_sent';
            } catch (\Throwable) { $result['status'] = 'email_failed'; }
        } else {
            $gateway = new PhoneGateway($this->db);
            $route = $gateway->route($actor['partner_id'], $method);
            if ($route) {
                try {
                    $gateway->enqueue($actor['partner_id'], $method, $target, $text, 'manual', 'consent:' . $row['id'] . ':' . $method . ':' . $now, 0, $now, $now + self::LINK_TTL, (string)($actor['name'] ?? ''));
                } catch (\Throwable $e) {
                    // Gönderilemeyen mesajın bağlantısı saklanmaz; hasta sahibinin elindeki önceki bağlantı çalışmaya devam eder.
                    $this->db->prepare('DELETE FROM clinic_consent_link WHERE token_hash=?')->execute([hash('sha256', $token)]);
                    throw $e;
                }
                $result['status'] = $method === 'whatsapp' && $route === 'assist' ? 'assist' : 'queued';
            }
            $result['whatsappLink'] = PhoneGateway::waLink($target, $text);
        }
        $this->audit($actor, 'consent.send.' . $method, $row['id']);
        return $result;
    }

    private function storeLink(string $token, array $row, string $method, string $target, int $now): void
    {
        // Önceki bağlantılar silinmez: hasta sahibi ilk gelen SMS'e de, sonraki WhatsApp/e-postaya da tıklayabilir.
        // Yalnız süresi geçmiş olanlar temizlenir ve form başına en çok 8 bağlantı tutulur.
        $this->db->prepare('DELETE FROM clinic_consent_link WHERE expires_at<? LIMIT 500')->execute([$now - 30 * 86400]);
        $this->db->prepare('DELETE FROM clinic_consent_link WHERE consent_id=? AND expires_at<?')->execute([$row['id'], $now]);
        $keep = $this->db->prepare('SELECT token_hash FROM clinic_consent_link WHERE consent_id=? ORDER BY created_at DESC LIMIT 7,100');
        $keep->execute([$row['id']]);
        foreach ($keep->fetchAll(PDO::FETCH_COLUMN) as $old) $this->db->prepare('DELETE FROM clinic_consent_link WHERE token_hash=?')->execute([$old]);
        $this->db->prepare('INSERT INTO clinic_consent_link(token_hash,consent_id,partner_id,method,target,expires_at,created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([hash('sha256', $token), $row['id'], $row['partner_id'], $method, mb_substr($target, 0, 160), $now + self::LINK_TTL, $now]);
    }

    // ---------------- Hesapsız imza bağlantısı (/k/…) ----------------

    private function byToken(string $token, int $now, bool $lock = false): array
    {
        if (!preg_match('/\A[A-Za-z0-9]{10}\z/', $token)) throw new RuntimeException('Bağlantı geçersiz.', 404);
        try {
            $q = $this->db->prepare('SELECT * FROM clinic_consent_link WHERE token_hash=?' . ($lock ? ' FOR UPDATE' : ''));
            $q->execute([hash('sha256', $token)]);
            $link = $q->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException) { $link = false; }
        if (!$link) throw new RuntimeException('Bağlantı geçersiz veya kullanılmış.', 404);
        if ((int)$link['expires_at'] < $now) throw new RuntimeException('Bağlantının süresi doldu. Kliniğinizden yeni bağlantı isteyin.', 410);
        $row = $this->row($link['partner_id'], $link['consent_id'], $lock);
        if (in_array($row['status'], ['signed', 'declined'], true)) throw new RuntimeException('Bu form zaten yanıtlandı; yanıtınız kliniğe iletildi. Teşekkür ederiz.', 410);
        if ($row['status'] !== 'pending') throw new RuntimeException('Bu form klinik tarafından iptal edildi. Sorunuz için kliniğinizi arayın.', 410);
        return ['link' => $link, 'row' => $row];
    }

    /** Bağlantıyla açılan sayfa için formun metni (yalnız bekleyen form). */
    public function openLink(string $token, int $now): array
    {
        ['row' => $row] = $this->byToken($token, $now);
        $clinic = (string)($this->db->query('SELECT name FROM partner_account WHERE id=' . $this->db->quote($row['partner_id']))->fetchColumn() ?: '');
        $head = $this->letterhead($row['partner_id'], $row['branch_id']);
        return ['clinic' => $head['name'] ?: $clinic, 'title' => $row['title'], 'body' => $row['body'], 'hash' => $row['body_hash'], 'letterhead' => $head];
    }

    public function decideLink(string $token, object $input, int $now, array $server): array
    {
        ['link' => $link, 'row' => $first] = $this->byToken($token, $now);
        $input->agree = ($input->read ?? $input->agree ?? false) === true;
        $actor = ['partner_id' => $first['partner_id'], 'account_id' => '', 'name' => ''];
        $out = $this->decide($actor, $first['id'], $input, $now, $server, $link['method'],
            function (bool $lock) use ($token, $now) { return $this->byToken($token, $now, $lock)['row']; });
        // Bağlantılar silinmez: imzadan sonra aynı veya başka kanaldaki bağlantıya tıklayan "zaten yanıtlandı" görür
        // (byToken formun durumuna bakar). Süresi geçenler sonraki gönderimlerde temizlenir.
        // Hasta sahibine giden bağlantıyla imzalandıysa: hesabı yoksa/şifresizse şifre oluşturma adımı, varsa giriş.
        $access = [];
        if ($out['status'] === 'signed' && $first['customer_id'] !== '' && in_array($link['method'], ['sms', 'whatsapp', 'email'], true)) {
            try { $access = (new ClientPermit($this->db, $this->origin))->ownerAccess($first['partner_id'], $first['customer_id'], $now, $link['method'] !== 'email'); } catch (\Throwable) { $access = []; }
        }
        return ['status' => $out['status']] + $access;
    }

    /** Hesapsız imza sayfası (permit-sign.js ve permit-sign.css ile aynı imza alanı). */
    public static function linkPage(array $doc): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        return '<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
            . '<title>' . $e($doc['title']) . '</title><link rel="stylesheet" href="/permit-sign.css?v=4"></head><body><main class="pm">'
            . self::letterheadHtml($doc['letterhead'] ?? [], $doc['clinic'])
            . '<div id="pmFlow"><header class="pm-head"><h1>' . $e($doc['title']) . '</h1>'
            . '<p>Formu okuyup onaylıyorsanız adınızı yazın ve imza alanına imzanızı atın.</p></header>'
            . '<section class="pm-card"><div class="pm-text" dir="auto" style="white-space:pre-wrap">' . $e($doc['body']) . '</div></section>'
            . '<form class="pm-card pm-form" id="pmForm" data-hash="' . $e($doc['hash']) . '" data-kind="consent" novalidate>'
            . '<label class="pm-choice pm-read"><input type="checkbox" name="read" required><span>Formu okudum, anladım. Bilgilendirildiğimi ve onay verdiğimi beyan ederim.</span></label>'
            . '<label class="pm-field">Adınız ve soyadınız<input name="signerName" autocomplete="name" maxlength="120" required></label>'
            . '<div class="pm-sign"><canvas id="pmPad" width="900" height="300" aria-label="İmza alanı"></canvas><button type="button" id="pmClear" class="pm-link">İmzayı temizle</button><span class="pm-hint">Parmağınızla veya kalemle imzanızı atın</span></div>'
            . '<p class="pm-error" id="pmError" role="alert"></p>'
            . '<div class="pm-actions"><button type="submit" class="pm-primary">Onaylıyorum ve imzalıyorum</button><button type="button" id="pmDecline" class="pm-secondary">Onaylamıyorum</button></div>'
            . '<p class="pm-muted">Belge kimliği: <code>' . $e(substr($doc['hash'], 0, 16)) . '</code> · İmzaladığınızda tarih, saat ve cihaz bilgisi kayıt altına alınır.</p></form>'
            . '<section class="pm-card pm-done" id="pmDone" hidden><h2>Teşekkürler</h2><p id="pmDoneText"></p></section></div>'
            . ClientPermit::moods($e)
            . self::branchesHtml($doc['letterhead'] ?? [])
            . '<script src="/permit-sign.js?v=4" type="module"></script></main></body></html>';
    }

    /** Hesapsız imza sayfasının antedi: logo, klinik adı, adres ve telefon. */
    private static function letterheadHtml(array $h, string $clinic): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $name = ($h['name'] ?? '') ?: $clinic;
        $logo = !empty($h['logo']) && is_string($h['logo']) && str_starts_with($h['logo'], '/yasal/')
            ? '<img src="' . $e($h['logo']) . '" alt="" width="64" height="64" style="width:64px;height:64px;object-fit:contain;border-radius:10px;background:#fff;flex:none">'
            : '';
        $branch = $h['branch'] ?? null;
        $lines = array_filter([($h['address'] ?? '') ?: trim(($branch['name'] ?? '') . (($branch['city'] ?? '') !== '' ? ' · ' . $branch['city'] : '')),
            ($h['phone'] ?? '') !== '' ? 'Tel: ' . $h['phone'] : '', $h['email'] ?? '', $h['web'] ?? '']);
        return '<section class="pm-card" style="display:flex;gap:14px;align-items:center">' . $logo . '<div style="min-width:0"><strong style="font-size:1.15rem">' . $e($name) . '</strong>'
            . ($branch && ($branch['name'] ?? '') !== '' && count($h['branches'] ?? []) ? '<div>' . $e($branch['name']) . ' şubesi</div>' : '')
            . implode('', array_map(static fn($l) => '<div style="opacity:.8;font-size:.9rem;overflow-wrap:anywhere">' . $e((string)$l) . '</div>', $lines)) . '</div></section>';
    }

    private static function branchesHtml(array $h): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        if (empty($h['branches'])) return '';
        $rows = array_map(static fn($b) => '<li><strong>' . $e($b['name']) . '</strong>' . ($b['city'] !== '' ? ' · ' . $e($b['city']) : '') . ($b['phone'] !== '' ? ' · ' . $e($b['phone']) : '') . '</li>', $h['branches']);
        return '<section class="pm-card pm-muted" style="font-size:.85rem"><strong>Şubelerimiz</strong><ul style="margin:.4rem 0 0;padding-inline-start:1.1rem">' . implode('', $rows) . '</ul></section>';
    }

    public function cancel(array $actor, string $id, int $now): array
    {
        $this->clinic($actor, true);
        $this->db->beginTransaction();
        try {
            $row = $this->visibleRow($actor, self::id($id), true);
            if ($row['status'] !== 'pending') throw new RuntimeException('Yalnızca imza bekleyen form iptal edilebilir.', 409);
            $this->db->prepare("UPDATE clinic_consent SET status='cancelled',decided_at=?,note=? WHERE id=?")
                ->execute([$now, mb_substr('İptal: ' . ($actor['name'] ?? ''), 0, 500, 'UTF-8'), $row['id']]);
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        $this->audit($actor, 'consent.cancel', $id);
        return self::out($this->row($actor['partner_id'], $id), true);
    }

    /** Klinikte, aynı cihazda hasta sahibinin imzası. */
    public function signInClinic(array $actor, string $id, object $input, int $now, array $server): array
    {
        $this->clinic($actor, true);
        // Yüz yüze: personel kimliği gördüğünü onaylar; kayıtta "yüz yüze" ve doğrulayan personel görünür.
        $inPerson = ($input->inPerson ?? false) === true;
        if ($inPerson && ($input->verifiedInPerson ?? false) !== true) throw new RuntimeException('Yüz yüze imzada kimliği doğruladığınızı işaretleyin.', 422);
        if ($inPerson) $input->reason = $input->reason ?? '';
        $out = $this->decide($actor, $id, $input, $now, $server, $inPerson ? 'in-person' : 'clinic', fn(bool $lock) => $this->visibleRow($actor, self::id($id), $lock));
        if ($inPerson) {
            $this->db->prepare('UPDATE clinic_consent SET note=? WHERE id=?')->execute([mb_substr('Kimlik yüz yüze doğrulandı: ' . ($actor['name'] ?? ''), 0, 500, 'UTF-8'), $out['id']]);
            $out['note'] = 'Kimlik yüz yüze doğrulandı: ' . ($actor['name'] ?? '');
        }
        return $out;
    }

    // ---------------- Hasta sahibi tarafı ----------------

    private function ownerScope(array $actor): string
    {
        if ($actor['role'] !== 'customer') throw new RuntimeException('Hasta sahibi hesabı gerekli.', 403);
        $state = $this->state($actor, ['clients' => [(string)$actor['customer_id']]]);
        $branch = ClinicAccess::branch($state, $actor['branch_id']);
        return ($branch->sharedWith ?? '') ?: $branch->id;
    }

    private function ownerRow(array $actor, string $id, bool $lock = false): array
    {
        $branch = $this->ownerScope($actor);
        $row = $this->row($actor['partner_id'], self::id($id), $lock);
        if ($row['customer_id'] !== $actor['customer_id'] || $row['branch_id'] !== $branch || $row['status'] === 'cancelled') {
            throw new RuntimeException('Onam formu bulunamadı.', 404);
        }
        return $row;
    }

    public function ownerList(array $actor): array
    {
        $branch = $this->ownerScope($actor);
        $q = $this->db->prepare('SELECT ' . self::LIST_FIELDS . " FROM clinic_consent WHERE partner_id=? AND customer_id=? AND branch_id=? AND status<>'cancelled' ORDER BY status='pending' DESC, created_at DESC LIMIT 100");
        $q->execute([$actor['partner_id'], $actor['customer_id'], $branch]);
        return array_map(static fn($row) => self::out($row, false), $q->fetchAll(PDO::FETCH_ASSOC));
    }

    private function ownerGet(array $actor, string $id): array
    {
        $out = self::out($this->ownerRow($actor, $id), true);
        $out['letterhead'] = $this->letterhead($actor['partner_id'], (string)$out['branch']);
        return $out;
    }

    public function ownerDecide(array $actor, string $id, object $input, int $now, array $server): array
    {
        return $this->decide($actor, $id, $input, $now, $server, 'portal', fn(bool $lock) => $this->ownerRow($actor, $id, $lock));
    }

    private function decide(array $actor, string $id, object $input, int $now, array $server, string $channel, callable $load): array
    {
        $decision = $input->decision ?? 'sign';
        if (!in_array($decision, ['sign', 'decline'], true)) throw new RuntimeException('İşlem geçersiz.', 422);
        $name = self::text($input->signerName ?? null, 120, 'Adınızı ve soyadınızı yazın.');
        if (mb_strlen($name, 'UTF-8') < 3) throw new RuntimeException('Adınızı ve soyadınızı yazın.', 422);
        $signature = null;
        $note = '';
        if ($decision === 'sign') {
            if (($input->agree ?? false) !== true) throw new RuntimeException('Metni okuduğunuzu onaylayın.', 422);
            $signature = $input->signature ?? null;
            if (!is_string($signature) || strlen($signature) > 400000 || !preg_match('~\Adata:image/png;base64,([A-Za-z0-9+/=]+)\z~D', $signature, $parts)) {
                throw new RuntimeException('Lütfen imza alanına imzanızı atın.', 422);
            }
            $bytes = base64_decode($parts[1], true);
            $info = $bytes === false ? false : @getimagesizefromstring($bytes);
            if (!$info || $info['mime'] !== 'image/png' || $info[0] > 2400 || $info[1] > 1200 || $info[0] < 100) {
                throw new RuntimeException('İmza görseli geçersiz.', 422);
            }
            if (($input->hash ?? '') === '' || !is_string($input->hash)) throw new RuntimeException('Belge sürümü doğrulanamadı.', 422);
        } else {
            $note = isset($input->reason) && $input->reason !== '' ? self::text($input->reason, 500, 'Açıklama en çok 500 karakter olabilir.') : '';
        }
        $this->db->beginTransaction();
        try {
            $row = $load(true);
            if ($row['status'] !== 'pending') throw new RuntimeException('Bu form zaten yanıtlanmış.', 409);
            if (!hash_equals($row['body_hash'], self::hash($row['title'], $row['body']))) throw new RuntimeException('Belge bütünlüğü doğrulanamadı.', 409);
            if ($decision === 'sign' && !hash_equals($row['body_hash'], (string)$input->hash)) {
                throw new RuntimeException('Form siz okurken değişti; lütfen sayfayı yenileyin.', 409);
            }
            $agent = mb_substr(preg_replace('/[\x00-\x1F\x7F]/', '', (string)($server['HTTP_USER_AGENT'] ?? '')), 0, 255, 'UTF-8');
            $ip = substr(preg_replace('/[^0-9a-fA-F:.]/', '', (string)($server['REMOTE_ADDR'] ?? '')), 0, 64);
            $this->db->prepare('UPDATE clinic_consent SET status=?,decided_at=?,signer_name=?,signer_channel=?,signer_ip=?,signer_agent=?,signature=?,note=? WHERE id=?')
                ->execute([$decision === 'sign' ? 'signed' : 'declined', $now, $name, $channel, $ip, $agent, $signature, $note, $row['id']]);
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        $this->audit($actor, 'consent.' . $decision, $id);
        // İmzalayan cihazın kimliği (marka/model, işletim sistemi, tarayıcı, IP, ekran…) ayrı kayıtta saklanır.
        try { (new SignDevice($this->db))->save('consent', $row['id'], $actor['partner_id'], SignDevice::capture($server, $input->device ?? null, $now) + ['channel' => $channel]); } catch (\Throwable) {}
        return self::out($this->row($actor['partner_id'], $id), true);
    }

    private function audit(array $actor, string $action, string $id): void
    {
        try {
            $this->db->prepare('INSERT INTO clinic_audit(partner_id,account_id,action) VALUES (?,?,?)')
                ->execute([$actor['partner_id'], $actor['account_id'] ?? '', $action . ':' . $id]);
        } catch (\PDOException) {
            // Denetim kaydı yazılamazsa işlem yine tamamlanır.
        }
    }
}
