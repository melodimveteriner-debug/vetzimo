<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

require_once __DIR__.'/SmsProvider.php';

/**
 * SMS uyum katmanı (BTK / İYS / ticari elektronik ileti kuralları ve operatör süzgeçleri).
 *
 * - clean(): Operatör süzgecine takılan ve mesajı Unicode'a (70 karakter, 2-4 kat kredi) düşüren işaretleri sadeleştirir:
 *   · • “ ” ‘ ’ – — … emoji, görünmez karakterler, bölünmez boşluk, şapkalı harfler. Türkçe harfler (ç ğ ı ö ş ü) korunur.
 * - isCommercial(): Ticari ileti mi? Kampanya/indirim/doğum günü kutlaması gibi iletiler ticaridir (önceden onay, kimlik
 *   ve ret yolu zorunlu); randevu, aşı hatırlatması, şifre, onam, ödeme bilgisi bilgilendirmedir.
 * - commercial(): Ticari iletiye işletme adını (hizmet sağlayıcı kimliği) ve ücretsiz ret yolunu ekler (yoksa).
 * - lint(): Önizlemede gösterilecek uyarı anahtarları.
 *
 * Kurallar tek yerde: bütün SMS'ler PhoneGateway::enqueue içinde clean() ile geçer; ticari olanlar gönderimde mesaj başına
 * İYS süzgeciyle (SmsProvider::sendSms) gider, bilgilendirmeler İYS kontrolüne takılmaz.
 */
final class SmsCompliance
{
    /** Ticari ileti İYS kodları (Netgsm): 11 = bireysel, 12 = tacir. 0 / boş = bilgilendirme. */
    public const COMMERCIAL = ['11', '12'];
    public const DEFAULT_OPT_OUT = 'Ret: iys.org.tr';

    private const MAP = [
        '·' => '-', '•' => '-', '∙' => '-', '●' => '-', '▪' => '-', '◦' => '-', '‧' => '-',
        '“' => '"', '”' => '"', '„' => '"', '«' => '"', '»' => '"', '‘' => "'", '’' => "'", '‚' => "'", '´' => "'", '`' => "'",
        '–' => '-', '—' => '-', '‒' => '-', '―' => '-', '−' => '-', '‐' => '-', '‑' => '-',
        '…' => '...', '₺' => 'TL', '×' => 'x', '→' => '->', '←' => '<-', '⇒' => '=>', '≥' => '>=', '≤' => '<=', '½' => '1/2',
        'â' => 'a', 'Â' => 'A', 'î' => 'i', 'Î' => 'I', 'û' => 'u', 'Û' => 'U', 'ê' => 'e', 'Ê' => 'E', 'ô' => 'o', 'Ô' => 'O',
        "\u{00A0}" => ' ', "\u{2007}" => ' ', "\u{2009}" => ' ', "\u{200A}" => ' ', "\u{202F}" => ' ', "\u{2002}" => ' ', "\u{2003}" => ' ',
        "\u{200B}" => '', "\u{200C}" => '', "\u{200D}" => '', "\u{2060}" => '', "\u{FEFF}" => '', "\u{00AD}" => '', "\u{FE0F}" => '', "\u{FE0E}" => '',
        "\r\n" => "\n", "\r" => "\n", "\t" => ' ',
    ];

    /** Kısa bağlantı kodu uzunluğu ve alfabesi (karışan 0/O, 1/l/I yok). */
    private const LINK_ALPHABET = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    public const LINK_LEN = 10;
    private const LINK_TTL = 30 * 86400;
    /** Toplu mesajda aynı kişiye: 24 saatte en çok 1, 30 günde en çok 4 (operatör şikâyet/spam puanı). */
    public const BULK_PER_RECIPIENT_DAY = 1;
    public const BULK_PER_RECIPIENT_MONTH = 4;
    /** Yasal/operatör gönderim saatleri (Türkiye saati, dakika): hatırlatma 08:30-21:00, toplu ve ticari 09:00-20:00. */
    public const REMINDER_HOURS = [510, 1260];
    public const BULK_HOURS = [540, 1200];
    /** Yasal saat kuralı açık mı (yalnız saatten bağımsız davranışı ölçen testler kapatır; uygulamada her zaman açık). */
    public static bool $enforceHours = true;

    /** Operatör süzgeçlerinde sık takılan kısaltılmış bağlantı servisleri. */
    private const SHORTENERS = ['bit.ly', 'tinyurl.com', 'goo.gl', 't.ly', 'is.gd', 'cutt.ly', 'ow.ly', 'rebrand.ly', 'shorturl.at', 'tiny.cc', 'rb.gy', 'v.gd', 'bl.ink', 's.id', 't.co', 'buff.ly', 'lnkd.in'];

    /** Bilgilendirme iletisinde geçerse "ticari olabilir" uyarısı veren sözcükler (küçük harf, Türkçe). */
    private const PROMO = ['kampanya', 'indirim', 'fırsat', 'firsat', 'kazandınız', 'kazandiniz', 'hediye', 'bedava', 'promosyon', 'son gün', 'son gun',
        'kaçırmayın', 'kacirmayin', 'özel fiyat', 'ozel fiyat', '% ', '%1', '%2', '%3', '%4', '%5', 'kupon', 'çekiliş', 'cekilis', 'sınırlı süre', 'sinirli sure'];

    /** Merkezde ayarlanan ret satırı (SmsProvider ayarı); okunamazsa varsayılan. */
    public static function optOut(\PDO $db): string
    {
        try { $v = (string)((new SmsProvider($db))->settings()['optOut'] ?? ''); } catch (\Throwable) { $v = ''; }
        return trim($v) !== '' ? $v : self::DEFAULT_OPT_OUT;
    }

    /** Metni SMS için sadeleştirir (anlam değişmez). Boş satırlar korunur, çoklu boşluklar teke iner. */
    public static function clean(string $text): string
    {
        $t = strtr($text, self::MAP);
        // Emoji ve resimli semboller (SMS'i Unicode'a düşürür, süzgeçte puan kaybettirir).
        $t = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{1F1E6}-\x{1F1FF}\x{E0020}-\x{E007F}\x{2190}-\x{21FF}\x{2700}-\x{27BF}\x{2300}-\x{23FF}\x{25A0}-\x{25FF}]/u', '', $t) ?? $t;
        // Diğer görünmez/biçim karakterleri.
        $t = preg_replace('/[\p{Cf}\p{Co}]/u', '', $t) ?? $t;
        // Art arda ünlem/soru işareti spam süzgeçlerinde puan kaybettirir: tek işarete iner.
        $t = preg_replace('/!{2,}/', '!', $t) ?? $t;
        $t = preg_replace('/\?{2,}/', '?', $t) ?? $t;
        $t = preg_replace('/[ ]{2,}/', ' ', $t) ?? $t;
        $t = preg_replace('/ +\n/', "\n", $t) ?? $t;
        $t = preg_replace('/\n{3,}/', "\n\n", $t) ?? $t;
        return trim($t);
    }

    /** İleti ticari mi? $iys = kullanıcının seçtiği tür ('0','11','12'), $kind = otomatik mesaj türü. */
    public static function isCommercial(string $iys, string $kind = ''): bool
    {
        if (in_array($iys, self::COMMERCIAL, true)) return true;
        return in_array($kind, ['patientBirthday', 'customerBirthday', 'birthday', 'campaign'], true);
    }

    /** Ticari iletiye kimlik (işletme adı) ve ret yolu ekler; zaten varsa dokunmaz. */
    public static function commercial(string $text, string $clinic, string $optOut = self::DEFAULT_OPT_OUT): string
    {
        $text = self::clean($text);
        $clinic = self::clean($clinic);
        $optOut = trim(self::clean($optOut)) ?: self::DEFAULT_OPT_OUT;
        $low = mb_strtolower($text, 'UTF-8');
        if ($clinic !== '' && !str_contains($low, mb_strtolower($clinic, 'UTF-8'))) $text .= ' - '.$clinic;
        if (!self::hasOptOut($text)) $text .= "\n".$optOut;
        return $text;
    }

    /** Metinde ret (iletiden çıkma) yolu var mı? */
    public static function hasOptOut(string $text): bool
    {
        $low = mb_strtolower($text, 'UTF-8');
        return str_contains($low, 'iys.org.tr') || (bool)preg_match('/\b(ret|red|iptal|abonelik)\b[^\n]{0,40}\b(yaz|gönder|gonder|sms|için|icin|:)/u', $low)
            || (bool)preg_match('/\bret\s*:/u', $low);
    }

    /** Kısaltılmış bağlantı var mı? */
    public static function hasShortener(string $text): bool
    {
        $low = mb_strtolower($text, 'UTF-8');
        foreach (self::SHORTENERS as $host) if (preg_match('~(^|[\s/(])'.preg_quote($host, '~').'/~u', $low)) return true;
        return false;
    }

    public static function hasLink(string $text): bool
    {
        return (bool)preg_match('~https?://|www\.|\b[a-z0-9-]+\.(com|net|org|tr|me|ly|gl|io|co|app|link|info|biz|xyz|site|online)(/|\b)~iu', $text);
    }

    /** Bilgilendirme olarak seçilmiş metin ticari sözcük içeriyor mu? */
    public static function looksPromotional(string $text): bool
    {
        $low = mb_strtolower($text, 'UTF-8');
        foreach (self::PROMO as $w) if (str_contains($low, $w)) return true;
        return false;
    }

    /**
     * Önizleme uyarıları. $sample doldurulmuş (temizlenmiş) örnek metin, $template kullanıcının yazdığı ham şablon.
     * @return list<string>
     */
    public static function lint(string $template, string $sample, bool $commercial, bool $ascii = false): array
    {
        $tips = [];
        if ($template !== '' && self::clean($template) !== trim($template)) $tips[] = 'cleaned';
        if ($sample !== '') {
            $plan = SmsProvider::plan($ascii ? PhoneGateway::gsm($sample) : $sample);
            if ($plan['encoding'] === 'UNICODE') $tips[] = 'unicode';
            if ($plan['segments'] > 1) $tips[] = 'long';
        }
        $src = $template !== '' ? $template : $sample;
        if (self::hasShortener($src)) $tips[] = 'shortlink';
        elseif (self::hasLink($src)) $tips[] = 'link';
        $letters = preg_replace('/[^\p{L}]/u', '', preg_replace('/\{[a-z_]+\}/', '', $src) ?? '') ?? '';
        $upper = preg_match_all('/\p{Lu}/u', $letters);
        if (mb_strlen($letters, 'UTF-8') >= 20 && $upper / max(1, mb_strlen($letters, 'UTF-8')) > 0.4) $tips[] = 'caps';
        if (preg_match('/!{2,}/', $src) || substr_count($src, '!') >= 3) $tips[] = 'exclaim';
        if (!$commercial && self::looksPromotional($src)) $tips[] = 'promo';
        if ($commercial) $tips[] = 'commercial';
        if (!str_contains($template, '{sahip}')) $tips[] = 'personal';
        return $tips;
    }

    // ───────────────────────────── kısa ve güvenli bağlantı ─────────────────────────────
    /**
     * SMS'teki kendi uzun bağlantılarımızı (ör. /app#aktivasyon/<64 karakter>) "alanadi/k/<10 karakter>" biçimine çevirir.
     * Uzun, rastgele görünen ve # içeren bağlantılar Google Mesajlar ve operatör süzgeçlerinde oltalama (spam) sayılır.
     * Kod bağlantıdan türetilir (aynı bağlantı = aynı kod), böylece "aynı metin 24 saatte bir kez" koruması bozulmaz.
     * Yalnız bizim uygulama bağlantılarımız kısaltılır; kısaltma servisleri (bit.ly vb.) hiç kullanılmaz.
     */
    public static function shortLinks(\PDO $db, string $text, int $now): string
    {
        return preg_replace_callback('~(?:https?://)?((?:[a-z0-9-]+\.)+[a-z]{2,})(/app#[a-z]+/[A-Za-z0-9_-]{24,}|/app/?\?[^\s]{24,}|/[a-z-]+/[A-Za-z0-9_-]{40,})(?=[\s).,;!?]|$)~iu',
            static function (array $m) use ($db, $now): string {
                $url = 'https://'.strtolower($m[1]).$m[2];
                $code = self::linkCode($url);
                try {
                    if (!self::linkSchema($db)) return $m[0];
                    $db->prepare('INSERT INTO sms_link (code,url,created_at,expires_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE expires_at=GREATEST(expires_at,VALUES(expires_at))')
                        ->execute([$code, mb_substr($url, 0, 600), $now, $now + self::LINK_TTL]);
                } catch (\PDOException $e) { error_log('VetZimo sms link: '.$e->getCode()); return $m[0]; }
                return strtolower($m[1]).'/k/'.$code;
            }, $text) ?? $text;
    }

    private static function linkCode(string $url): string
    {
        $raw = hash('sha256', 'vz-sms-link|'.$url, true);
        $out = ''; $n = strlen(self::LINK_ALPHABET);
        for ($i = 0; $i < self::LINK_LEN; $i++) $out .= self::LINK_ALPHABET[ord($raw[$i]) % $n];
        return $out;
    }

    private static bool $linkSchema = false;
    public static function linkSchema(\PDO $db): bool
    {
        if (self::$linkSchema) return true;
        // Tablo kurulum göçüyle gelir (2026-12-17-001-sms-link.sql). CREATE TABLE açık işlemi (transaction) sessizce kapattığı
        // için yalnız tablo yoksa ve işlem dışındaysak oluşturulur; işlem içindeyse kısaltma atlanır (bağlantı uzun kalır).
        if ($db->query("SHOW TABLES LIKE 'sms_link'")->fetchColumn() !== false) return self::$linkSchema = true;
        if ($db->inTransaction()) return false;
        $db->exec('CREATE TABLE IF NOT EXISTS sms_link (code char(10) NOT NULL PRIMARY KEY, url varchar(600) NOT NULL, created_at int unsigned NOT NULL, expires_at int unsigned NOT NULL, hits int unsigned NOT NULL DEFAULT 0, KEY exp (expires_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
        return self::$linkSchema = true;
    }

    /** Kısa bağlantının hedefi (süresi dolmuşsa / yoksa null). */
    public static function resolveLink(\PDO $db, string $code, int $now): ?string
    {
        if (!preg_match('/\A[A-Za-z0-9]{'.self::LINK_LEN.'}\z/', $code)) return null;
        try {
            if (!self::linkSchema($db)) return null;
            $q = $db->prepare('SELECT url FROM sms_link WHERE code=? AND expires_at>?');
            $q->execute([$code, $now]);
            $url = $q->fetchColumn();
            if (!is_string($url)) return null;
            $db->prepare('UPDATE sms_link SET hits=hits+1 WHERE code=?')->execute([$code]);
            if (random_int(1, 200) === 1) $db->prepare('DELETE FROM sms_link WHERE expires_at<? LIMIT 500')->execute([$now - 86400]);
            return $url;
        } catch (\PDOException) { return null; }
    }

    /** Metindeki bağlantı sayısı. */
    public static function linkCount(string $text): int
    {
        $text = preg_replace('~(?:https?://)?(?:www\.)?iys\.org\.tr\S*~iu', '', $text) ?? $text; // yasal ret satırı sayılmaz
        return (int)preg_match_all('~https?://\S+|www\.\S+|\b(?:[a-z0-9-]+\.)+(?:com|net|org|tr|me|ly|gl|io|co|app|link|info|biz|xyz|site|online)(?:/\S*)?~iu', $text);
    }

    /**
     * Toplu/ticari mesaj içerik kuralları (kuyruğa alınmadan önce, ihlalde mesaj reddedilir):
     * kısaltma servisi bağlantısı yasak, en çok 1 bağlantı.
     */
    public static function bulkGuard(string $text): void
    {
        if (self::hasShortener($text)) throw new \RuntimeException('Toplu mesajda bit.ly gibi kısaltılmış bağlantı kullanılamaz; operatörler bu mesajları spam sayar. Kendi alan adınızı yazın.', 422);
        if (self::linkCount($text) > 1) throw new \RuntimeException('Toplu mesajda en çok 1 bağlantı olabilir (spam süzgeci).', 422);
    }

    /** Mesajda gönderen kimliği (klinik adı ya da VetZimo) yoksa başa "Ad: " ekler. */
    public static function brand(string $text, string $name): string
    {
        $name = trim(self::clean($name));
        if ($name === '') return $text;
        // Bağlantılar (ör. vetzimo.com/k/..) kimlik sayılmaz; yalnız düz metindeki ad aranır.
        $low = mb_strtolower((string)preg_replace('~\S*[a-z0-9-]\.[a-z]{2,}\S*~iu', ' ', $text), 'UTF-8');
        $short = mb_strtolower(mb_substr($name, 0, 40, 'UTF-8'), 'UTF-8');
        if (str_contains($low, $short) || str_starts_with(ltrim($low), 'vetzimo')) return $text;
        // İlk kelime (ör. "Melodim Veteriner" → "melodim") geçiyorsa kimlik zaten var sayılır.
        $first = mb_strtolower((string)preg_split('/\s+/u', $name)[0], 'UTF-8');
        if (mb_strlen($first, 'UTF-8') >= 4 && str_contains($low, $first)) return $text;
        return mb_substr($name, 0, 40, 'UTF-8').': '.$text;
    }

    /** Türkiye saatine göre [başlangıç, bitiş) dakika aralığı içinde mi; değilse açılmasına kalan saniye. */
    public static function legalWait(int $priority, int $now): int
    {
        if ($priority <= 0 || !self::$enforceHours) return 0;
        [$a, $b] = $priority === 1 ? self::REMINDER_HOURS : self::BULK_HOURS;
        $local = (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'));
        $t = (int)$local->format('G') * 60 + (int)$local->format('i');
        if ($t >= $a && $t < $b) return 0;
        return max(60, (($a - $t + 1440) % 1440) * 60 - (int)$local->format('s'));
    }
}
