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
}
