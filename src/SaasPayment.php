<?php
declare(strict_types=1);
namespace VetNet\Cpanel;
require_once __DIR__ . '/CenterSlots.php';

use PDO;
use RuntimeException;

/**
 * Abonelik mağazası: demo/denemeden pakete geçiş, yenileme, üst paket ve ek paket. Kredi kartı ya da EFT/havale.
 * Kart: TEB Sanal POS (3D Pay Hosting, TebPos) açıksa her yeni kart ödemesi TEB'den alınır; TEB kapalıyken eski PayTR yolu çalışır.
 * Paket/kredi YALNIZ ödeme bankadan teyit edilince açılır (TEB: bankanın API sorgusu; PayTR: imzalı bildirim),
 * aynı sipariş iki kez açılmaz (satır kilidi + durum koşulu), çift tahsilat otomatik iptal edilir (Void) ya da iade için yöneticiye düşer.
 * Havale bildirimi yönetici onayıyla açılır. Mağaza bilgileri yönetici panelinden girilir, gizli anahtarlar şifreli saklanır.
 */
final class SaasPayment
{
    private const SETTINGS_ID = CenterSlots::PAYTR; // eski …0002 bildirim ayarlarıyla çakışıyordu (CenterSlots onarır)
    private const ENDPOINT = 'https://www.paytr.com/odeme/api/get-token';

    public function __construct(private readonly PDO $db, private readonly string $key, private readonly array $config = []) {}

    // ---------------- Ayarlar ----------------
    public function settings(bool $withSecrets = false): array
    {
        CenterSlots::repair($this->db);
        $q = $this->db->prepare("SELECT payload FROM center_management WHERE id=? AND kind='paytr'");
        $q->execute([self::SETTINGS_ID]);
        $s = json_decode((string)$q->fetchColumn(), true) ?: [];
        $out = ['enabled' => ($s['enabled'] ?? false) === true, 'merchantId' => (string)($s['merchantId'] ?? ''), 'test' => ($s['test'] ?? true) === true,
            'hasKey' => ($s['key'] ?? '') !== '', 'hasSalt' => ($s['salt'] ?? '') !== ''];
        if ($withSecrets) {
            $out['key'] = ($s['key'] ?? '') !== '' ? Totp::decrypt($s['key'], $this->key) : '';
            $out['salt'] = ($s['salt'] ?? '') !== '' ? Totp::decrypt($s['salt'], $this->key) : '';
        }
        return $out;
    }

    public function saveSettings(object $b): array
    {
        CenterSlots::repair($this->db);
        $q = $this->db->prepare("SELECT payload FROM center_management WHERE id=? AND kind='paytr'");
        $q->execute([self::SETTINGS_ID]);
        $old = json_decode((string)$q->fetchColumn(), true) ?: [];
        $merchant = trim((string)($b->merchantId ?? ''));
        if ($merchant !== '' && !preg_match('/\A[0-9]{3,12}\z/', $merchant)) throw new RuntimeException('PayTR mağaza numarası yalnız rakamlardan oluşur.', 422);
        $new = ['enabled' => ($b->enabled ?? false) === true, 'merchantId' => $merchant, 'test' => ($b->test ?? true) === true,
            'key' => $old['key'] ?? '', 'salt' => $old['salt'] ?? ''];
        foreach (['key', 'salt'] as $f) {
            $v = trim((string)($b->$f ?? ''));
            if ($v === '') continue;
            if (!preg_match('/\A[A-Za-z0-9]{8,64}\z/', $v)) throw new RuntimeException('PayTR mağaza '.($f === 'key' ? 'parolası' : 'gizli anahtarı').' geçersiz.', 422);
            $new[$f] = Totp::encrypt($v, $this->key);
        }
        if ($new['enabled'] && ($new['merchantId'] === '' || $new['key'] === '' || $new['salt'] === '')) throw new RuntimeException('Kart ödemesini açmak için mağaza numarası, parola ve gizli anahtar gerekli.', 422);
        $this->db->prepare("INSERT INTO center_management(id,kind,payload) VALUES (?,'paytr',?) ON DUPLICATE KEY UPDATE payload=VALUES(payload)")
            ->execute([self::SETTINGS_ID, json_encode($new, JSON_THROW_ON_ERROR)]);
        return $this->settings();
    }

    private function bank(): ?string
    {
        $q = $this->db->query("SELECT payload FROM center_management WHERE kind='shop_bank' ORDER BY updated_at DESC LIMIT 1");
        $s = json_decode((string)$q->fetchColumn(), true);
        return $s && ($s['enabled'] ?? '') === 'yes' ? implode(' · ', array_filter([$s['bankName'] ?? '', $s['beneficiary'], $s['iban']])) : null;
    }

    public function methods(): array
    {
        return ['card' => $this->gateway() !== '', 'bank' => $this->bank() !== null];
    }

    /** Yeni kart ödemelerinin gideceği altyapı: TEB açıksa her zaman TEB; değilse (eski kurulum) PayTR; ikisi de kapalıysa ''. */
    public function gateway(): string
    {
        if ($this->teb()->enabled()) return 'teb';
        return $this->settings()['enabled'] ? 'paytr' : '';
    }

    private function teb(): TebPos
    {
        return new TebPos($this->db, $this->key, $this->config);
    }

    // ---------------- Fiyat ----------------
    public static function amount(array $plan, string $period): ?int
    {
        $price = $plan[$period] ?? null;
        if (!is_int($price) || $price <= 0) return null;
        return ($plan['vat'] ?? 'included') === 'excluded' ? (int)round($price * 1.2) : $price;
    }

    // ---------------- Sipariş ----------------
    public function orders(string $partner): array
    {
        $q = $this->db->prepare('SELECT id,plan_id,plan_name,period,amount,method,status,reference,instruction,starts_on,ends_on,created_at,paid_at FROM saas_order WHERE partner_id=? AND status<>\'cancelled\' ORDER BY created_at DESC LIMIT 100');
        $q->execute([$partner]);
        return array_map(static fn($r) => ['amount' => (int)$r['amount'], 'created_at' => (int)$r['created_at'], 'paid_at' => $r['paid_at'] === null ? null : (int)$r['paid_at'], 'instruction' => self::visible((string)$r['instruction'])] + $r, $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Kart: PayTR ödeme sayfası jetonu döner; havale: talimat döner. Aynı istek kimliği tekrar gönderilirse aynı sipariş döner. */
    public function order(array $actor, object $b, string $ip, string $origin, int $now): array
    {
        $request = (string)($b->requestId ?? '');
        $method = (string)($b->method ?? '');
        $period = (string)($b->period ?? '');
        if (!preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $request) || !in_array($method, ['card', 'bank'], true) || !in_array($period, ['monthly', 'yearly'], true)) {
            throw new RuntimeException('Sipariş bilgilerini kontrol edin.', 422);
        }
        $plan = (new Commerce($this->db))->publishedCatalog()[(string)($b->planId ?? '')] ?? null;
        $amount = $plan ? self::amount($plan, $period) : null;
        if (!$plan || $amount === null) throw new RuntimeException('Bu paket çevrim içi satışta değil; teklif için destek talebi açın.', 422);
        $id = substr(hash('sha256', 'saas:'.$actor['partner_id'].':'.$request), 0, 32);
        $q = $this->db->prepare('SELECT * FROM saas_order WHERE id=?');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $bank = $this->bank();
            if ($method === 'bank' && !$bank) throw new RuntimeException('Havale ile ödeme şu anda kapalı.', 422);
            if ($method === 'card' && $this->gateway() === '') throw new RuntimeException('Kartla ödeme şu anda kapalı.', 422);
            $this->db->prepare('INSERT INTO saas_order(id,partner_id,plan_id,plan_name,period,amount,method,status,instruction,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id, $actor['partner_id'], $plan['id'], mb_substr($plan['name'], 0, 120), $period, $amount, $method, 'pending',
                    $method === 'bank' ? 'Açıklamaya sipariş numarasını yazın: '.strtoupper(substr($id, 0, 10)).' · '.$bank : '', mb_substr((string)($actor['name'] ?? ''), 0, 120), $now]);
            $q->execute([$id]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
        }
        if ($row['plan_id'] !== $plan['id'] || $row['period'] !== $period) throw new RuntimeException('Sipariş anahtarı başka bir paket için kullanılmış.', 409);
        if ($row['method'] === 'card' && $row['status'] === 'pending' && ($card = $this->cardStart($row, $actor, $ip, $origin, $now)) !== null) return ['id' => $id, 'method' => 'card'] + $card;
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return ['id' => $id, 'method' => $row['method'], 'status' => $row['status'], 'instruction' => $row['instruction']];
    }

    /** Ek paket siparişi (SMS, WhatsApp, kullanıcı, şube, kayıt, depolama, diğer): kart (PayTR) veya havale. */
    public function addonOrder(array $actor, object $b, string $ip, string $origin, int $now): array
    {
        $request = (string)($b->requestId ?? '');
        $method = (string)($b->method ?? '');
        if (!preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $request) || !in_array($method, ['card', 'bank'], true)) throw new RuntimeException('Sipariş bilgilerini kontrol edin.', 422);
        $addons = new AddonPackages($this->db);
        if (!$addons->eligible((string)$actor['partner_id'])) throw new RuntimeException('Ek paketler ücretli aktif aboneliği olan klinikler içindir.', 403);
        $pkg = $addons->find((string)($b->packageId ?? ''));
        $amount = $pkg ? AddonPackages::amount($pkg) : null;
        if (!$pkg || $amount === null) throw new RuntimeException('Bu ek paket şu anda satışta değil.', 422);
        $id = substr(hash('sha256', 'addon:'.$actor['partner_id'].':'.$request), 0, 32);
        $q = $this->db->prepare('SELECT * FROM saas_order WHERE id=?');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $bank = $this->bank();
            if ($method === 'bank' && !$bank) throw new RuntimeException('Havale ile ödeme şu anda kapalı.', 422);
            if ($method === 'card' && $this->gateway() === '') throw new RuntimeException('Kartla ödeme şu anda kapalı.', 422);
            $mark = ' [ek:'.$pkg['kind'].':'.$pkg['quantity'].']';
            $text = $method === 'bank' ? mb_substr('Açıklamaya sipariş numarasını yazın: '.strtoupper(substr($id, 0, 10)).' · '.$bank, 0, 400 - strlen($mark)) : '';
            $this->db->prepare('INSERT INTO saas_order(id,partner_id,plan_id,plan_name,period,amount,method,status,instruction,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id, $actor['partner_id'], mb_substr('addon:'.$pkg['id'], 0, 32), mb_substr('Ek paket · '.$pkg['name'], 0, 120), 'addon', $amount, $method, 'pending',
                    $text.$mark, mb_substr((string)($actor['name'] ?? ''), 0, 120), $now]);
            $q->execute([$id]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
        }
        if ($row['plan_id'] !== mb_substr('addon:'.$pkg['id'], 0, 32)) throw new RuntimeException('Sipariş anahtarı başka bir paket için kullanılmış.', 409);
        if ($row['method'] === 'card' && $row['status'] === 'pending' && ($card = $this->cardStart($row, $actor, $ip, $origin, $now)) !== null) return ['id' => $id, 'method' => 'card'] + $card;
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return ['id' => $id, 'method' => $row['method'], 'status' => $row['status'], 'instruction' => self::visible($row['instruction'])];
    }

    /** Talimattaki iç işaret ([ek:tür:adet]) bayiye gösterilmez. */
    public static function visible(string $instruction): string
    {
        return trim((string)preg_replace('/\s*\[ek:[a-z]+:\d+\]\z/', '', $instruction));
    }

    private function token(array $row, array $actor, string $ip, string $origin): string
    {
        $s = $this->settings(true);
        $q = $this->db->prepare('SELECT name,email,phone FROM partner_account WHERE id=?');
        $q->execute([$row['partner_id']]);
        $p = $q->fetch(PDO::FETCH_ASSOC) ?: ['name' => '', 'email' => '', 'phone' => ''];
        $email = filter_var($p['email'], FILTER_VALIDATE_EMAIL) ? $p['email'] : 'odeme@vetzimo.com';
        $amount = (string)$row['amount'];
        $basket = base64_encode(json_encode([[$row['plan_name'].($row['period'] === 'addon' ? '' : ' · '.($row['period'] === 'yearly' ? 'Yıllık' : 'Aylık')), number_format($row['amount'] / 100, 2, '.', ''), 1]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $test = $s['test'] ? '1' : '0';
        $hash = $s['merchantId'].$ip.$row['id'].$email.$amount.$basket.'0'.'0'.'TL'.$test;
        $fields = ['merchant_id' => $s['merchantId'], 'user_ip' => $ip, 'merchant_oid' => $row['id'], 'email' => $email, 'payment_amount' => $amount,
            'paytr_token' => base64_encode(hash_hmac('sha256', $hash.$s['salt'], $s['key'], true)), 'user_basket' => $basket, 'debug_on' => $s['test'] ? '1' : '0',
            'no_installment' => '0', 'max_installment' => '0', 'user_name' => mb_substr($p['name'] ?: 'VetZimo bayi', 0, 60), 'user_address' => 'Türkiye',
            'user_phone' => preg_replace('/\D/', '', $p['phone']) ?: '05000000000', 'merchant_ok_url' => $origin.'/clinic#kredi-magazasi/odeme-tamam',
            'merchant_fail_url' => $origin.'/clinic#kredi-magazasi/odeme-hata', 'timeout_limit' => '30', 'currency' => 'TL', 'test_mode' => $test, 'lang' => 'tr'];
        $endpoint = (string)($this->config['paytrEndpoint'] ?? self::ENDPOINT);
        if ($endpoint !== self::ENDPOINT && !preg_match('~\Ahttp://127\.0\.0\.1:\d+/~', $endpoint)) throw new RuntimeException('Ödeme adresi geçersiz.', 503);
        $c = curl_init($endpoint);
        curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => false]);
        $raw = curl_exec($c);
        curl_close($c);
        $res = is_string($raw) ? json_decode($raw, true) : null;
        if (($res['status'] ?? '') !== 'success' || !is_string($res['token'] ?? null) || !preg_match('/\A[A-Za-z0-9]{8,128}\z/', $res['token'])) {
            throw new RuntimeException('Ödeme sayfası açılamadı'.(isset($res['reason']) ? ': '.mb_substr((string)$res['reason'], 0, 160) : '.'), 502);
        }
        return 'https://www.paytr.com/odeme/guvenli/'.$res['token'];
    }

    // ---------------- Kart: TEB Sanal POS ----------------
    /**
     * Bekleyen kart siparişi için ödeme başlatır. TEB: yeni bir deneme (benzersiz banka sipariş no) açar ve bayiyi bankaya
     * taşıyacak tek kullanımlık adres döner. Aynı siparişin önceki denemesi bankada tahsil edilmişse yeni deneme açılmaz (null).
     */
    private function cardStart(array $row, array $actor, string $ip, string $origin, int $now): ?array
    {
        $gw = $this->gateway();
        if ($gw === '') throw new RuntimeException('Kartla ödeme şu anda kapalı.', 422);
        if ($gw === 'paytr') return ['gateway' => 'paytr', 'iframe' => $this->token($row, $actor, $ip, $origin)];
        $teb = $this->teb();
        $teb->ensure();
        // Önceki (bankaya gidilmiş) denemeler önce bankadan sorulur: ödeme alınmışsa ikinci kez ödetilmez.
        $q = $this->db->prepare("SELECT oid FROM saas_card_attempt WHERE order_id=? AND status IN ('open','hold') AND launches>0 ORDER BY created_at DESC LIMIT 3");
        $q->execute([$row['id']]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $oid) if (in_array($this->tebSettle((string)$oid, null, $now), ['paid', 'dup'], true)) return null;
        $q = $this->db->prepare("SELECT status FROM saas_order WHERE id=?");
        $q->execute([$row['id']]);
        if ($q->fetchColumn() !== 'pending') return null;
        $q = $this->db->prepare("SELECT COUNT(*) FROM saas_card_attempt WHERE order_id=?");
        $q->execute([$row['id']]);
        if ((int)$q->fetchColumn() >= 12) throw new RuntimeException('Bu sipariş için çok fazla ödeme denemesi yapıldı. Yeni bir sipariş oluşturun veya havale seçin.', 429);
        $oid = substr($row['id'], 0, 24).'-'.bin2hex(random_bytes(4));
        $token = bin2hex(random_bytes(16));
        $this->db->prepare("INSERT INTO saas_card_attempt(oid,order_id,partner_id,gateway,amount,token,status,test,ip,created_at) VALUES (?,?,?,'teb',?,?,'open',?,?,?)")
            ->execute([$oid, $row['id'], $row['partner_id'], (int)$row['amount'], $token, $teb->settings()['test'] ? 1 : 0, mb_substr($ip, 0, 64), $now]);
        return ['gateway' => 'teb', 'go' => '/api/saas/teb/go/'.$token];
    }

    /** Tek kullanımlık yönlendirme: yalnız siparişin sahibi bayi, 30 dakika içinde, en fazla 3 kez açabilir. */
    public function tebLaunch(string $token, array $actor, string $origin, int $now): array
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $token)) throw new RuntimeException('Ödeme bağlantısı geçersiz.', 404);
        $teb = $this->teb();
        $teb->ensure();
        $q = $this->db->prepare("SELECT a.*,o.status AS order_status,o.amount AS order_amount FROM saas_card_attempt a JOIN saas_order o ON o.id=a.order_id WHERE a.token=?");
        $q->execute([$token]);
        $a = $q->fetch(PDO::FETCH_ASSOC);
        if (!$a || !hash_equals((string)$a['partner_id'], (string)$actor['partner_id'])) throw new RuntimeException('Ödeme bağlantısı geçersiz.', 404);
        if ($a['status'] !== 'open' || $a['order_status'] !== 'pending' || (int)$a['order_amount'] !== (int)$a['amount']) throw new RuntimeException('Bu ödeme adımı tamamlanmış ya da kapanmış. Mağazadan durumu kontrol edin.', 409);
        if ($now - (int)$a['created_at'] > 1800 || (int)$a['launches'] >= 3) throw new RuntimeException('Ödeme bağlantısının süresi doldu. Mağazadan yeniden “Güvenli ödemeye geç” deyin.', 410);
        $u = $this->db->prepare("UPDATE saas_card_attempt SET launches=launches+1,launched_at=? WHERE oid=? AND status='open' AND launches<3");
        $u->execute([$now, $a['oid']]);
        if (!$u->rowCount()) throw new RuntimeException('Ödeme bağlantısının süresi doldu.', 410);
        return $teb->form($a, $origin);
    }

    /**
     * Bankadan dönen tarayıcı isteği (okUrl/failUrl). Gövde ham olarak okunur, imza doğrulanır; paket kararı yine de bankanın
     * API'sindeki kesin duruma göre verilir. Sonuç: paid (açıldı) / failed / checking (banka teyidi bekleniyor).
     */
    public function tebReturn(string $raw, int $now): string
    {
        if ($raw === '' || strlen($raw) > 16384) return 'failed';
        $teb = $this->teb();
        $teb->ensure();
        $ret = $teb->readReturn(TebPos::parseBody($raw));
        if (!preg_match('/\A[a-f0-9]{24}-[a-f0-9]{8}\z/', $ret['oid'])) return 'failed';
        $r = $this->tebSettle($ret['oid'], $ret, $now);
        return match ($r) { 'paid', 'dup' => 'paid', 'declined', 'unknown', 'expired', 'voided', 'refunded', 'refund' => 'failed', default => 'checking' };
    }

    /**
     * Bir denemenin kesin sonucunu bankadan sorup uygular. Tek doğruluk kaynağı bankanın ORDERSTATUS yanıtıdır:
     * - approved + tutar eşit → sipariş kilitlenir, hâlâ bekliyorsa paket/kredi açılır; zaten ödenmişse bu tahsilat çifttir → Void.
     * - declined / (bankada yok + imzalı ret dönüşü) → deneme reddedildi (sipariş açık kalır, tekrar denenebilir).
     * - yanıt yok / çelişki → bekletilir (hold), zamanlanmış görev ve yönetici tekrar sorar.
     */
    private function tebSettle(string $oid, ?array $ret, int $now): string
    {
        $q = $this->db->prepare('SELECT * FROM saas_card_attempt WHERE oid=?');
        $q->execute([$oid]);
        $a = $q->fetch(PDO::FETCH_ASSOC);
        if (!$a) return 'unknown';
        if (!in_array($a['status'], ['open', 'hold'], true)) return (string)$a['status'];
        $bank = $this->teb()->status($oid);
        $mark = fn(string $status, string $note, array $from = ['open', 'hold']) => $this->db->prepare('UPDATE saas_card_attempt SET status=?,note=?,checks=checks+1,checked_at=?,finished_at=?,md_status=?,proc_code=? WHERE oid=? AND status IN ('.implode(',', array_fill(0, count($from), '?')).')')
            ->execute(array_merge([$status, mb_substr($note, 0, 255), $now, $now, $ret['md'] ?? $a['md_status'], $ret['proc'] ?? $a['proc_code'], $oid], $from));
        if ($bank['state'] === 'approved' && $bank['amount'] !== (int)$a['amount']) {
            $mark('hold', 'Banka tutarı ('.$bank['amount'].' kuruş) sipariş tutarıyla uyuşmuyor');
            if ($a['status'] !== 'hold') $this->alert((string)$a['order_id'], 'TEB ödemesi incelenmeli', 'bankadaki tutar sipariş tutarıyla uyuşmuyor; paket açılmadı. TEB panelinden kontrol edin.', 'teb-hold:'.$oid);
            return 'hold';
        }
        if ($bank['state'] === 'approved') {
            $result = 'unknown';
            $mine = true; // bu süreç durumu kendisi değiştirdiyse yan etkiler (bildirim, iptal) yalnız bir kez yapılır
            $this->db->beginTransaction();
            try {
                $o = $this->db->prepare("SELECT * FROM saas_order WHERE id=? FOR UPDATE");
                $o->execute([$a['order_id']]);
                $order = $o->fetch(PDO::FETCH_ASSOC);
                $l = $this->db->prepare("SELECT status FROM saas_card_attempt WHERE oid=? FOR UPDATE");
                $l->execute([$oid]);
                $now2 = (string)$l->fetchColumn();
                if (!in_array($now2, ['open', 'hold'], true)) { $result = $now2; $mine = false; }
                elseif ($order && in_array($order['status'], ['pending', 'cancelled'], true) && $order['method'] === 'card' && (int)$order['amount'] === (int)$a['amount']) {
                    $this->activate($order, $now);
                    $this->db->prepare("UPDATE saas_card_attempt SET status='paid',auth_code=?,trans_id=?,proc_code='00',md_status=?,note='',checks=checks+1,checked_at=?,finished_at=? WHERE oid=?")
                        ->execute([$bank['auth'], $bank['trans'], $ret['md'] ?? $a['md_status'], $now, $now, $oid]);
                    $this->db->prepare("UPDATE saas_order SET reference=? WHERE id=?")->execute([mb_substr('TEB '.$oid.($bank['auth'] !== '' ? ' · onay '.$bank['auth'] : ''), 0, 100), $order['id']]);
                    $result = 'paid';
                } else {
                    $this->db->prepare("UPDATE saas_card_attempt SET status='dup',auth_code=?,trans_id=?,note='Sipariş zaten ödenmiş: ikinci tahsilat',checks=checks+1,checked_at=?,finished_at=? WHERE oid=?")
                        ->execute([$bank['auth'], $bank['trans'], $now, $now, $oid]);
                    $result = 'dup';
                }
                $this->db->commit();
            } catch (\Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
            if ($mine && $result === 'paid') {
                $this->alert((string)$a['order_id'], 'Kartla ödeme alındı', ($order['period'] ?? '') === 'addon' ? 'TEB Sanal POS ile ödendi; ek paket kredisi otomatik tanımlandı.' : 'TEB Sanal POS ile ödendi; abonelik otomatik açıldı/yenilendi.', 'card:'.$a['order_id']);
            }
            if ($mine && $result === 'dup') {
                // Çift tahsilat: aynı gün otomatik iptal; olmazsa yöneticiye iade görevi.
                $voided = $this->teb()->void($oid);
                $this->db->prepare("UPDATE saas_card_attempt SET status=?,note=? WHERE oid=? AND status='dup'")
                    ->execute([$voided ? 'voided' : 'refund', $voided ? 'Çift ödeme bankada otomatik iptal edildi' : 'Çift ödeme: TEB iadesi gerekli', $oid]);
                $this->alert((string)$a['order_id'], $voided ? 'Çift kart ödemesi iptal edildi' : 'Çift kart ödemesi: iade gerekli',
                    $voided ? 'aynı sipariş için ikinci tahsilat bankada otomatik iptal edildi.' : 'aynı sipariş ikinci kez ödendi; Ödeme Kanalları’ndan “İade et” ile geri verin.', 'teb-dup:'.$oid);
            }
            return $result;
        }
        $retDeclined = $ret && $ret['valid'] && !$ret['approved'];
        // Bankanın imzalı ret dönüşü kesin olumsuzdur (paket açtırmaz, yalnız denemeyi kapatır).
        if ($bank['state'] === 'declined' || ($bank['state'] !== 'approved' && $retDeclined)) {
            $mark('declined', $ret['message'] ?? ($bank['state'] === 'declined' ? 'Banka ödemeyi onaylamadı' : 'Ödeme tamamlanmadı'));
            return 'declined';
        }
        if ($bank['state'] === 'missing' && !$ret && $now - (int)$a['created_at'] > 7200) {
            $mark('expired', 'Bankaya ödeme ulaşmadı (yarıda bırakıldı)');
            return 'expired';
        }
        // Belirsiz: imzalı "onaylandı" dönüşü var ama banka teyidi yok ya da çelişkili → bekletilir ve yöneticiye bildirilir.
        $hold = $ret && $ret['valid'] && $ret['approved'];
        $this->db->prepare('UPDATE saas_card_attempt SET status=?,note=?,checks=checks+1,checked_at=?,md_status=?,proc_code=?,auth_code=? WHERE oid=? AND status IN (\'open\',\'hold\')')
            ->execute([$hold || $a['status'] === 'hold' ? 'hold' : 'open', $hold ? 'Banka teyidi bekleniyor' : (string)$a['note'], $now, $ret['md'] ?? $a['md_status'], $ret['proc'] ?? $a['proc_code'], $ret['auth'] ?? $a['auth_code'], $oid]);
        if ($hold && $a['status'] !== 'hold') $this->alert((string)$a['order_id'], 'TEB ödemesi teyit bekliyor', 'banka “onaylandı” dedi ama API teyidi alınamadı; paket teyitten sonra açılacak. Gerekirse Ödeme Kanalları’ndan sorgulayın.', 'teb-hold:'.$oid);
        return $hold ? 'hold' : 'open';
    }

    /** Zamanlanmış görev: bankaya gidip dönüşü gelmeyen (tarayıcı kapanan) ve bekletilen denemeleri bankadan sorar. */
    public function tebReconcile(int $now, int $limit = 40): array
    {
        $teb = $this->teb();
        $teb->ensure();
        $this->db->prepare("UPDATE saas_card_attempt SET status='expired',note='Bankaya gidilmedi',finished_at=? WHERE status='open' AND launches=0 AND created_at<?")
            ->execute([$now, $now - 86400]);
        $q = $this->db->prepare("SELECT oid FROM saas_card_attempt WHERE status IN ('open','hold') AND launches>0 AND launched_at<? AND created_at>? AND checked_at<? ORDER BY checked_at LIMIT ".max(1, min(200, $limit)));
        $q->execute([$now - 90, $now - 14 * 86400, $now - 240]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $oid) {
            try { $r = $this->tebSettle((string)$oid, null, $now); }
            catch (\Throwable $e) { error_log('VetZimo TEB reconcile: '.get_class($e)); $r = 'error'; }
            $out[$r] = ($out[$r] ?? 0) + 1;
        }
        return $out;
    }

    /** Yönetici: denemeyi bankadan yeniden sorgula. */
    public function adminTebCheck(object $b, int $now): array
    {
        $oid = (string)($b->oid ?? '');
        if (!preg_match('/\A[a-f0-9]{24}-[a-f0-9]{8}\z/', $oid)) throw new RuntimeException('Deneme numarası geçersiz.', 422);
        $this->teb()->ensure();
        return ['result' => $this->tebSettle($oid, null, $now)];
    }

    /** Yönetici (yalnız merkez sahibi): çift tahsilatın iadesi. Yalnız "iade gerekli" durumundaki deneme için, tam tutar. */
    public function adminTebRefund(object $b, int $now): array
    {
        $oid = (string)($b->oid ?? '');
        if (!preg_match('/\A[a-f0-9]{24}-[a-f0-9]{8}\z/', $oid) || ($b->confirm ?? false) !== true) throw new RuntimeException('İadeyi onaylayın.', 422);
        $this->teb()->ensure();
        $u = $this->db->prepare("UPDATE saas_card_attempt SET status='refunding',checked_at=? WHERE oid=? AND status='refund'");
        $u->execute([$now, $oid]);
        if (!$u->rowCount()) throw new RuntimeException('İade bekleyen çift ödeme bulunamadı.', 409);
        $q = $this->db->prepare('SELECT amount FROM saas_card_attempt WHERE oid=?');
        $q->execute([$oid]);
        $ok = false;
        try { $ok = $this->teb()->void($oid) || $this->teb()->refund($oid, (int)$q->fetchColumn()); }
        finally {
            $this->db->prepare("UPDATE saas_card_attempt SET status=?,note=?,finished_at=? WHERE oid=? AND status='refunding'")
                ->execute([$ok ? 'refunded' : 'refund', $ok ? 'Çift ödeme iade edildi' : 'İade bankada reddedildi; TEB panelinden iade edin', $now, $oid]);
        }
        if (!$ok) throw new RuntimeException('Banka iadeyi kabul etmedi. TEB üye işyeri panelinden iade edin.', 502);
        return ['ok' => true];
    }

    /** Yönetici: bankada (TEB panelinde) tahsilatı gördüğü bekletilen deneme için paketi elle açar (havale onayı gibi). */
    public function adminTebApprove(object $b, int $now): void
    {
        $oid = (string)($b->oid ?? '');
        if (!preg_match('/\A[a-f0-9]{24}-[a-f0-9]{8}\z/', $oid)) throw new RuntimeException('Deneme numarası geçersiz.', 422);
        if (($b->verified ?? false) !== true) throw new RuntimeException('Tahsilatı TEB panelinde gördüğünüzü işaretleyin.', 422);
        $this->teb()->ensure();
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT order_id FROM saas_card_attempt WHERE oid=?');
            $q->execute([$oid]);
            $orderId = (string)$q->fetchColumn();
            $o = $this->db->prepare("SELECT * FROM saas_order WHERE id=? FOR UPDATE");
            $o->execute([$orderId]);
            $order = $o->fetch(PDO::FETCH_ASSOC);
            $l = $this->db->prepare("SELECT status,amount FROM saas_card_attempt WHERE oid=? FOR UPDATE");
            $l->execute([$oid]);
            $a = $l->fetch(PDO::FETCH_ASSOC);
            if (!$order || !$a || $a['status'] !== 'hold' || !in_array($order['status'], ['pending', 'cancelled'], true) || (int)$order['amount'] !== (int)$a['amount']) throw new RuntimeException('Onay bekleyen kart denemesi bulunamadı.', 409);
            $this->activate($order, $now);
            $this->db->prepare("UPDATE saas_card_attempt SET status='paid',note='Yönetici TEB panelinden doğruladı',finished_at=? WHERE oid=?")->execute([$now, $oid]);
            $this->db->prepare("UPDATE saas_order SET reference=? WHERE id=?")->execute([mb_substr('TEB '.$oid.' · elle doğrulandı', 0, 100), $orderId]);
            $this->db->commit();
        } catch (\Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }

    /**
     * Bayi yöneticisi vazgeçtiği siparişi kaldırır (Siparişlerim'de "Siparişi iptal et").
     * - Yalnız kendi siparişi; ödeme bekleyen, tamamlanmayan ya da reddedilen sipariş kaldırılabilir.
     * - Havale bildirimi yapılmış (yönetici kontrolünde) ya da ödenmiş sipariş kaldırılamaz.
     * - Satır silinmez, 'cancelled' olur: yönetici kayıtta görür, bayinin listesinden çıkar.
     * - Kart ödeme sayfası açıkken iptal edilip banka yine de onay verirse ödeme boşa gitmez: tebSettle/callback
     *   iptal edilmiş siparişi de açar (para alınmışsa paket verilir).
     */
    public function cancel(array $actor, object $b, int $now): array
    {
        $id = (string)($b->id ?? '');
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) throw new RuntimeException('Sipariş bulunamadı.', 404);
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT id,status,method FROM saas_order WHERE id=? AND partner_id=? FOR UPDATE');
            $q->execute([$id, $actor['partner_id']]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new RuntimeException('Sipariş bulunamadı.', 404);
            if ($row['status'] === 'cancelled') { $this->db->commit(); return ['ok' => true, 'already' => true]; }
            if ($row['status'] === 'review') throw new RuntimeException('Bu sipariş için havale bildirimi yapılmış; yönetici kontrolündeyken kaldırılamaz. Vazgeçtiyseniz destek talebi açın.', 409);
            if (!in_array($row['status'], ['pending', 'failed', 'rejected'], true)) throw new RuntimeException('Ödenmiş sipariş kaldırılamaz.', 409);
            $this->db->prepare("UPDATE saas_order SET status='cancelled',reference=? WHERE id=?")
                ->execute([mb_substr('Bayi iptal etti · '.gmdate('Y-m-d H:i', $now).' UTC', 0, 100), $id]);
            $this->db->commit();
        } catch (\Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
        return ['ok' => true, 'already' => false];
    }

    public function reference(array $actor, object $b): void
    {
        $id = (string)($b->id ?? '');
        $ref = trim((string)($b->reference ?? ''));
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id) || !preg_match('/\A[^\p{Cc}]{1,100}\z/u', $ref)) throw new RuntimeException('Geçerli banka işlem referansını girin.', 422);
        $q = $this->db->prepare("UPDATE saas_order SET reference=?,status='review' WHERE id=? AND partner_id=? AND method='bank' AND status='pending'");
        $q->execute([$ref, $id, $actor['partner_id']]);
        if (!$q->rowCount()) throw new RuntimeException('Ödeme bildirimi bekleyen sipariş bulunamadı.', 409);
        $this->alert($id, 'Havale bildirimi', 'havale bildirdi · referans: '.$ref.'. Bankada doğrulayıp Ödeme Kanalları’ndan onaylayın.', 'bank:'.$id);
    }

    /** Bayi ödeme olayı → yalnız merkez: panel uyarısı + yöneticiye SMS, WhatsApp ve e-posta (bayiye hiçbir şey gitmez). */
    private function alert(string $orderId, string $title, string $text, string $key): void
    {
        try {
            $q = $this->db->prepare('SELECT o.plan_name,o.period,o.amount,p.name FROM saas_order o LEFT JOIN partner_account p ON p.id=o.partner_id WHERE o.id=?');
            $q->execute([$orderId]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
            if (!$r) return;
            $money = number_format(((int)$r['amount']) / 100, 2, ',', '.').' TL';
            $body = ($r['name'] ?: 'Bayi').' · '.$r['plan_name'].($r['period'] === 'addon' ? '' : ' ('.($r['period'] === 'yearly' ? 'yıllık' : 'aylık').')').' · '.$money.' · '.$text;
            (new CenterContact($this->db, $this->key))->alert($title, $body, '/yonetim?tab=odeme-kanallari', 'saas:'.$key, time(), ['dealer']);
        } catch (\Throwable $e) { error_log('VetZimo payment alert: '.get_class($e)); }
    }

    /** PayTR sunucu bildirimi. İmza doğrulanmazsa hiçbir şey değişmez. Her durumda PayTR'ye "OK" dönülmesi gerekir (geçerli imzada). */
    public function callback(array $post, int $now): string
    {
        $s = $this->settings(true);
        if ($s['key'] === '' || $s['salt'] === '') throw new RuntimeException('Ödeme ayarı yok.', 503);
        $oid = (string)($post['merchant_oid'] ?? '');
        $status = (string)($post['status'] ?? '');
        $total = (string)($post['total_amount'] ?? '');
        $expected = base64_encode(hash_hmac('sha256', $oid.$s['salt'].$status.$total, $s['key'], true));
        if (!hash_equals($expected, (string)($post['hash'] ?? ''))) throw new RuntimeException('Ödeme bildirimi imzası geçersiz.', 400);
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare("SELECT * FROM saas_order WHERE id=? AND method='card' FOR UPDATE");
            $q->execute([$oid]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            // İptal edilmiş sipariş: yalnız başarılı ödeme gelirse paket açılır (para alınmışsa boşa gitmez); başarısızsa iptal kalır.
            if ($row && ($row['status'] === 'pending' || ($row['status'] === 'cancelled' && $status === 'success'))) {
                if ($status === 'success' && ctype_digit($total) && (int)$total >= (int)$row['amount']) {
                    $this->activate($row, $now);
                    $paidNow = true;
                } else {
                    $this->db->prepare("UPDATE saas_order SET status='failed',reference=? WHERE id=?")->execute([mb_substr((string)($post['failed_reason_msg'] ?? 'Ödeme tamamlanmadı'), 0, 100), $oid]);
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
        if (isset($paidNow)) $this->alert($oid, 'Kartla ödeme alındı', $row['period'] === 'addon' ? 'PayTR ile ödendi; ek paket kredisi otomatik tanımlandı.' : 'PayTR ile ödendi; abonelik otomatik yenilendi.', 'card:'.$oid);
        return 'OK';
    }

    /** Yönetici: havale siparişi onay/ret (onayda abonelik açılır). */
    public function review(object $b, int $now): void
    {
        $id = (string)($b->id ?? '');
        $action = (string)($b->action ?? '');
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id) || !in_array($action, ['approved', 'rejected'], true)) throw new RuntimeException('Karar geçersiz.', 422);
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare("SELECT * FROM saas_order WHERE id=? FOR UPDATE");
            $q->execute([$id]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row || !in_array($row['status'], ['review', 'pending'], true) || $row['method'] !== 'bank') throw new RuntimeException('Onay bekleyen havale siparişi bulunamadı.', 409);
            if ($action === 'approved') {
                if (($b->verified ?? false) !== true) throw new RuntimeException('Tutarın bankada doğrulandığını işaretleyin.', 422);
                $this->activate($row, $now);
            } else {
                $this->db->prepare("UPDATE saas_order SET status='rejected' WHERE id=?")->execute([$id]);
            }
            $this->db->commit();
        } catch (\Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }

    public function adminOrders(): array
    {
        $rows = array_map(static fn($r) => ['amount' => (int)$r['amount'], 'created_at' => (int)$r['created_at'], 'attempts' => []] + $r,
            $this->db->query('SELECT o.*,p.name AS partner_name FROM saas_order o LEFT JOIN partner_account p ON p.id=o.partner_id ORDER BY o.created_at DESC LIMIT 300')->fetchAll(PDO::FETCH_ASSOC));
        // TEB denemeleri (kart sipariş satırının altında: durum, banka onay kodu, not). Kart/anahtar bilgisi tutulmaz.
        $cards = array_values(array_filter(array_column(array_filter($rows, static fn($r) => $r['method'] === 'card'), 'id')));
        if ($cards) {
            $this->teb()->ensure();
            $q = $this->db->prepare('SELECT oid,order_id,amount,status,launches,test,proc_code,md_status,auth_code,note,created_at,finished_at FROM saas_card_attempt WHERE order_id IN ('.implode(',', array_fill(0, count($cards), '?')).') ORDER BY created_at DESC');
            $q->execute($cards);
            $by = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $a) $by[$a['order_id']][] = ['amount' => (int)$a['amount'], 'created_at' => (int)$a['created_at'], 'finished_at' => (int)$a['finished_at'], 'launches' => (int)$a['launches'], 'test' => (int)$a['test'] === 1] + $a;
            foreach ($rows as &$r) $r['attempts'] = $by[$r['id']] ?? [];
            unset($r);
        }
        return $rows;
    }

    /** Paket sırası: pakette "rank" varsa o, yoksa yıllık (yoksa aylık×12) fiyat. Büyük olan üst pakettir. */
    public static function rank(?array $plan): int
    {
        if (!$plan) return 0;
        if (isset($plan['rank']) && is_int($plan['rank'])) return $plan['rank'] * 1000000000;
        return (int)($plan['yearly'] ?? (isset($plan['monthly']) ? $plan['monthly'] * 12 : 0));
    }

    /** Bir paketin günlük bedeli (kuruş): yıllık/365, yoksa aylık/30. */
    private static function daily(?array $plan): float
    {
        if (!$plan) return 0.0;
        if (is_int($plan['yearly'] ?? null) && $plan['yearly'] > 0) return $plan['yearly'] / 365;
        if (is_int($plan['monthly'] ?? null) && $plan['monthly'] > 0) return $plan['monthly'] / 30;
        return 0.0;
    }

    /**
     * Ödenen dönemi açar (kartla ödemede otomatik, havalede yönetici/bayi departmanı onayıyla).
     * - Deneme (demo) sürüyorsa bugün biter, ücretli dönem bugün başlar.
     * - Aynı veya alt paket: yeni dönem mevcut ücretli/atanmış dönemin bitiminden sonra başlar (yenileme).
     * - Üst paket: bugün başlar; eski paketin kalan günleri bedel oranında yeni pakete gün olarak eklenir.
     */
    private function activate(array $row, int $now): void
    {
        if ($row['period'] === 'addon') {
            (new AddonPackages($this->db))->grant($row, $now);
            $this->db->prepare("UPDATE saas_order SET status='paid',paid_at=? WHERE id=?")->execute([$now, $row['id']]);
            return;
        }
        $tz = new \DateTimeZone('Europe/Istanbul');
        $today = (new \DateTimeImmutable('@'.$now))->setTimezone($tz)->setTime(0, 0);
        $todayS = $today->format('Y-m-d');
        $yesterday = $today->modify('-1 day')->format('Y-m-d');
        $catalog = (new Commerce($this->db))->catalog();
        $newPlan = $catalog[$row['plan_id']] ?? null;
        $q = $this->db->prepare('SELECT id,plan_id,kind,starts_on,ends_on FROM clinic_subscription WHERE partner_id=? AND ends_on>=? ORDER BY starts_on FOR UPDATE');
        $q->execute([$row['partner_id'], $todayS]);
        $terms = $q->fetchAll(PDO::FETCH_ASSOC);
        $current = null;
        foreach ($terms as $t) if (!in_array($t['kind'], ['trial', 'upgrade'], true) && $t['starts_on'] <= $todayS && $t['ends_on'] >= $todayS) $current = $t;
        $upgrade = $current && $current['plan_id'] !== $row['plan_id'] && self::rank($newPlan) > self::rank($catalog[$current['plan_id']] ?? null);
        $start = $today;
        $bonus = 0;
        foreach ($terms as $t) {
            if ($t['kind'] === 'trial' || $t['kind'] === 'upgrade') {
                if ($t['starts_on'] > $yesterday) $this->db->prepare('DELETE FROM clinic_subscription WHERE id=?')->execute([$t['id']]);
                else $this->db->prepare('UPDATE clinic_subscription SET ends_on=? WHERE id=?')->execute([$yesterday, $t['id']]);
                continue;
            }
            if ($upgrade) {
                // Kalan (bugün dahil) günlerin bedeli yeni paketin günlük bedeline bölünerek eklenir.
                $from = max($todayS, $t['starts_on']);
                $days = (int)(new \DateTimeImmutable($from, $tz))->diff((new \DateTimeImmutable($t['ends_on'], $tz))->modify('+1 day'))->days;
                $newDaily = self::daily($newPlan);
                if ($newDaily > 0) $bonus += (int)floor($days * self::daily($catalog[$t['plan_id']] ?? null) / $newDaily);
                if ($t['starts_on'] > $yesterday) $this->db->prepare('DELETE FROM clinic_subscription WHERE id=?')->execute([$t['id']]);
                else $this->db->prepare('UPDATE clinic_subscription SET ends_on=? WHERE id=?')->execute([$yesterday, $t['id']]);
                continue;
            }
            $after = (new \DateTimeImmutable($t['ends_on'], $tz))->modify('+1 day');
            if ($after > $start) $start = $after;
        }
        $end = $start->modify($row['period'] === 'yearly' ? '+1 year' : '+1 month')->modify('-1 day');
        if ($bonus > 0) $end = $end->modify('+'.$bonus.' days');
        $this->db->prepare('INSERT INTO clinic_subscription(partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES (?,?,?,?,?,?)')
            ->execute([$row['partner_id'], $row['plan_id'], $row['plan_name'], 'paid', $start->format('Y-m-d'), $end->format('Y-m-d')]);
        (new Commerce($this->db))->grantGift((string)$row['partner_id'], (string)$row['plan_id'], (int)$this->db->lastInsertId(), 'paid', $now);
        (new PartnerLifecycle($this->db))->reopen((string)$row['partner_id']);
        // Ücretli pakete geçen demo hesabı boş veritabanıyla devam eder: örnek kayıtlar kaldırılır (kullanıcının kendi kayıtları kalır).
        try { (new DemoSeed($this->db))->clear(new WorkspaceRepository($this->db), (string)$row['partner_id']); }
        catch (\Throwable $e) { error_log('VetZimo demo seed clear: '.get_class($e)); }
        $this->db->prepare("UPDATE saas_order SET status='paid',paid_at=?,starts_on=?,ends_on=? WHERE id=?")
            ->execute([$now, $start->format('Y-m-d'), $end->format('Y-m-d'), $row['id']]);
    }
}
