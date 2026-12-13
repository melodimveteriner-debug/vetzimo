<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

/**
 * Satış sitesinin dil sürümleri: her dil kendi adresinde (/en/, /de/platform/ozellikler …) sunucuda çevrilmiş HTML olarak sunulur;
 * arama motorları her dili ayrı sayfa olarak dizine ekler (hreflang + dile özel canonical + çevrilmiş başlık/açıklama).
 * Çeviri kaynağı tarayıcıdaki çeviriyle aynı katalogdur (public/ui-copy/{dil}.json).
 */
final class MarketI18n
{
    /** Türkçe asıl dildir ve öneksiz adreslerde kalır. */
    public const LANGS = ['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'];
    public const HREFLANG = ['tr'=>'tr','en'=>'en','de'=>'de','es'=>'es','fr'=>'fr','it'=>'it','nl'=>'nl','pt'=>'pt','id'=>'id','ru'=>'ru','zh'=>'zh-Hans','ja'=>'ja','ko'=>'ko','fa'=>'fa'];
    public const OG = ['tr'=>'tr_TR','en'=>'en_US','de'=>'de_DE','es'=>'es_ES','fr'=>'fr_FR','it'=>'it_IT','nl'=>'nl_NL','pt'=>'pt_BR','id'=>'id_ID','ru'=>'ru_RU','zh'=>'zh_CN','ja'=>'ja_JP','ko'=>'ko_KR','fa'=>'fa_IR'];
    /** Yalnız Türkçe yayımlanan sayfalar (hukuki metinler): dil sürümü üretilmez. */
    private const TR_ONLY = '~\A/platform/(?:yasal|gizlilik)(?:/|\z)~';
    private const INLINE = ['a','b','strong','em','i','u','code','kbd','mark','small','span'];
    private const BLOCK = 'p|li|dd|dt|td|th|h[1-6]|label|summary|figcaption|div|span|small|strong|a|button|em|b|blockquote';
    private const ATTRS = ['aria-label','placeholder','title','alt','data-label'];
    private const META = ['description','og:title','og:description','og:image:alt','twitter:title','twitter:description'];

    /** @var array<string,array<string,string>> */
    private static array $catalogs = [];

    /** "/en/platform/x" => ["en","/platform/x"], "/en/" => ["en","/platform"]; dil öneki yoksa null. */
    public static function split(string $path): ?array
    {
        if (!preg_match('~\A/([a-z]{2})(/.*)?\z~D', $path, $m) || !in_array($m[1], self::LANGS, true)) return null;
        $rest = rtrim($m[2] ?? '', '/');
        if ($rest === '') return [$m[1], '/platform'];
        if ($rest !== '/platform' && !str_starts_with($rest, '/platform/')) return null;
        return [$m[1], $rest];
    }

    public static function translatable(string $marketPath): bool
    {
        return preg_match(self::TR_ONLY, $marketPath) !== 1;
    }

    /** Sayfanın verilen dildeki adresi ("/platform" ana sayfadır). */
    public static function url(string $lang, string $marketPath): string
    {
        $path = $marketPath === '/platform' ? '/' : $marketPath;
        if ($lang === 'tr' || !in_array($lang, self::LANGS, true) || !self::translatable($marketPath)) return $path;
        return '/'.$lang.($path === '/' ? '/' : $path);
    }

    /** <link rel="alternate" hreflang> kümesi; x-default Türkçe (asıl) sayfadır. */
    public static function alternates(string $origin, string $marketPath): string
    {
        if (!self::translatable($marketPath)) return '';
        $origin = rtrim($origin, '/');
        $out = '';
        foreach (array_merge(['tr'], self::LANGS) as $lang) {
            $out .= '<link rel="alternate" hreflang="'.self::HREFLANG[$lang].'" href="'.htmlspecialchars($origin.self::url($lang, $marketPath), ENT_QUOTES, 'UTF-8').'">';
        }
        return $out.'<link rel="alternate" hreflang="x-default" href="'.htmlspecialchars($origin.self::url('tr', $marketPath), ENT_QUOTES, 'UTF-8').'">';
    }

    /** @return array<string,string> */
    public static function catalog(string $assets, string $lang): array
    {
        if (!isset(self::$catalogs[$lang])) {
            $file = rtrim($assets, '/').'/ui-copy/'.$lang.'.json';
            $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
            self::$catalogs[$lang] = is_array($data) ? $data : [];
        }
        return self::$catalogs[$lang];
    }

    /** Sayfanın tamamını çevirir ve iç bağlantıları aynı dilin adreslerine çevirir. */
    public static function render(string $html, string $lang, array $map): string
    {
        if (!$map) return $html;
        $keep = [];
        $protect = static function (string $chunk) use (&$keep): string {
            $keep[] = $chunk;
            return "\u{E000}".(count($keep) - 1)."\u{E001}";
        };
        // Arama motorları için yapılandırılmış veri (SSS vb.) sayfanın diliyle aynı olsun.
        $html = preg_replace_callback('~(<script type="application/ld\+json">)(.*?)(</script>)~s', static fn($m) => $m[1].self::jsonLd($m[2], $lang, $map).$m[3], $html) ?? $html;
        // Kod, stil ve ham metin alanlarına dokunulmaz.
        $html = preg_replace_callback('~<!--.*?-->|<(script|style|textarea|pre|code|template)\b[^>]*>.*?</\1>~si', static fn($m) => $protect($m[0]), $html) ?? $html;
        // Bağlantı/kalın içeren cümleler bütün olarak çevrilir ("Evet. <0>Abonelik</0>ndan …").
        $inl = implode('|', array_map(static fn($t) => '<'.$t.'\b[^>]*>[^<]*</'.$t.'>', self::INLINE));
        $html = preg_replace_callback('~<('.self::BLOCK.')(\s[^>]*)?>((?:[^<]++|'.$inl.')+)</\1>~u', static function ($m) use ($map, $protect) {
            $inner = $m[3];
            if (!preg_match_all('~[^<]++|<([a-z]+)\b[^>]*>([^<]*)</\1>~', $inner, $parts, PREG_SET_ORDER)) return $m[0];
            $key = ''; $tags = []; $hasText = false;
            foreach ($parts as $p) {
                if (($p[1] ?? '') === '') { $text = html_entity_decode($p[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'); $key .= $text; if (preg_match('/\p{L}/u', $text)) $hasText = true; continue; }
                preg_match('~\A<[^>]+>~', $p[0], $open);
                $key .= '<'.count($tags).'>'.html_entity_decode($p[2], ENT_QUOTES | ENT_HTML5, 'UTF-8').'</'.count($tags).'>';
                $tags[] = [$open[0], '</'.$p[1].'>'];
            }
            if (!$tags || !$hasText) return $m[0];
            $key = self::clean($key);
            $text = $map[$key] ?? null;
            if (!is_string($text) || $text === $key) return $m[0];
            $out = ''; $at = 0;
            if (preg_match_all('~<(\d+)>(.*?)</\1>~s', $text, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($found as $f) {
                    $tag = $tags[(int)$f[1][0]] ?? null;
                    if (!$tag) return $m[0];
                    $out .= self::esc(substr($text, $at, $f[0][1] - $at)).$tag[0].self::esc($f[2][0]).$tag[1];
                    $at = $f[0][1] + strlen($f[0][0]);
                }
            }
            $out .= self::esc(substr($text, $at));
            $lead = preg_match('~\A\s~', $inner) ? ' ' : '';
            $trail = preg_match('~\s\z~', $inner) ? ' ' : '';
            return '<'.$m[1].($m[2] ?? '').'>'.$protect($lead.$out.$trail).'</'.$m[1].'>';
        }, $html) ?? $html;
        // Kalan düz metinler ve öznitelikler.
        $tokens = preg_split('~(<[^>]*>)~', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        foreach ($tokens as $i => $token) {
            if ($token === '') continue;
            if ($token[0] === '<') { $tokens[$i] = self::attributes($token, $map); continue; }
            if (str_contains($token, "\u{E000}") || !preg_match('/\p{L}/u', $token)) continue;
            $value = html_entity_decode($token, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = self::lookup(self::clean($value), $map);
            if ($text !== null) $tokens[$i] = self::esc((string)preg_replace('~\S(?:.*\S)?~su', str_replace(['\\', '$'], ['\\\\', '\\$'], $text), $value, 1));
        }
        $html = implode('', $tokens);
        for ($n = 0; $n < 3 && str_contains($html, "\u{E000}"); $n++) {
            $html = preg_replace_callback("~\u{E000}(\d+)\u{E001}~u", static fn($m) => $keep[(int)$m[1]] ?? '', $html) ?? $html;
        }
        return self::links(self::faqLd($html), $lang);
    }

    /** SSS sayfasının yapılandırılmış verisi görünen (çevrilmiş) sorulardan yeniden kurulur; soru sayısı ve dil her zaman sayfayla aynıdır. */
    public static function faqLd(string $html): string
    {
        if (!str_contains($html, '"FAQPage"') || !preg_match_all('~<details id="soru-\d+"><summary>(.*?)</summary><div class="fq-answer">(.*?)</div></details>~s', $html, $found, PREG_SET_ORDER)) return $html;
        $plain = static fn(string $v): string => trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string)preg_replace('~</(?:p|li|h\d)>~i', '$0 ', $v)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $items = array_map(static fn($m) => ['@type' => 'Question', 'name' => $plain($m[1]), 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $plain($m[2])]], $found);
        $json = json_encode(['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
        if (!is_string($json)) return $html;
        return preg_replace_callback('~(<script type="application/ld\+json">)\{[^<]*?"FAQPage".*?(</script>)~s', static fn($m) => $m[1].$json.$m[2], $html, 1) ?? $html;
    }

    /** İç bağlantılar aynı dilde kalır (hukuki metinler Türkçe adreslerinde). */
    public static function links(string $html, string $lang): string
    {
        return preg_replace_callback('~(<a\b[^>]*\shref=")(/(?:platform(?:/[^"#?]*)?)?)([?#][^"]*)?(")~', static function ($m) use ($lang) {
            $path = $m[2] === '/' ? '/platform' : rtrim($m[2], '/');
            if ($path !== '/platform' && !str_starts_with($path, '/platform/')) return $m[0];
            return $m[1].self::url($lang, $path).($m[3] ?? '').$m[4];
        }, $html) ?? $html;
    }

    private static function attributes(string $tag, array $map): string
    {
        if (str_starts_with($tag, '<meta')) {
            if (!preg_match('~\s(?:name|property)="([^"]+)"~', $tag, $n) || !in_array($n[1], self::META, true)) return $tag;
            return preg_replace_callback('~(\scontent=")([^"]*)(")~', static fn($m) => $m[1].self::attr($m[2], $map).$m[3], $tag, 1) ?? $tag;
        }
        if (!preg_match('~\s(?:'.implode('|', self::ATTRS).')="~', $tag)) return $tag;
        return preg_replace_callback('~(\s(?:'.implode('|', self::ATTRS).')=")([^"]*)(")~', static fn($m) => $m[1].self::attr($m[2], $map).$m[3], $tag) ?? $tag;
    }

    private static function attr(string $raw, array $map): string
    {
        $value = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_match('/\p{L}/u', $value) ? self::lookup(self::clean($value), $map) : null;
        return $text === null ? $raw : htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }

    /** Tarayıcıdaki çeviriyle aynı kurallar: tam eşleşme, " · " ile birleşik parçalar, baştaki/sondaki ayraç ve sayılar. */
    public static function lookup(string $key, array $map, int $depth = 0): ?string
    {
        $exact = $map[$key] ?? null;
        if (is_string($exact) && $exact !== '') return $exact === $key ? null : $exact;
        if ($depth > 3 || $key === '' || mb_strlen($key, 'UTF-8') > 600 || !preg_match('/\p{L}/u', $key)) return null;
        if (str_contains($key, ' · ')) {
            $parts = explode(' · ', $key);
            $out = array_map(static fn($p) => self::lookup($p, $map, $depth + 1) ?? $p, $parts);
            if ($out !== $parts) return implode(' · ', $out);
        }
        $head = preg_match('/\A(?:[\s·•→←:,;–—+\-]|\p{Nd}+)+/u', $key, $h) ? $h[0] : '';
        $rest = substr($key, strlen($head));
        $tail = preg_match('/(?:\s*(?:[·•→←:,;.!?…–—\-]|\(\p{Nd}+\)|\p{Nd}+))+\s*\z/u', $rest, $t) ? $t[0] : '';
        $core = substr($rest, 0, strlen($rest) - strlen($tail));
        if (($head !== '' || $tail !== '') && preg_match('/\p{L}/u', $core)) {
            $done = self::lookup($core, $map, $depth + 1);
            if ($done !== null) return $head.$done.$tail;
        }
        return null;
    }

    /** JSON-LD içindeki metin alanları (name, text, description …) katalogla çevrilir; bağlantılı (<0>…</0>) anahtarlar düz metin olarak da eşlenir. */
    private static function jsonLd(string $raw, string $lang, array $map): string
    {
        $data = json_decode($raw, true);
        if (!is_array($data)) return $raw;
        $plain = static fn(string $v): string => (string)preg_replace('/\s+/u', '', (string)preg_replace('~</?\d+>~', '', $v));
        $rich = [];
        foreach ($map as $k => $v) if (is_string($v) && str_contains((string)$k, '<0>')) $rich[$plain((string)$k)] = trim((string)preg_replace('/\s+/u', ' ', (string)preg_replace('~</?\d+>~', '', $v)));
        $walk = static function ($node, ?string $field = null) use (&$walk, $map, $rich, $plain, $lang) {
            if (is_array($node)) { foreach ($node as $k => $v) $node[$k] = $walk($v, is_string($k) ? $k : $field); return $node; }
            if (!is_string($node)) return $node;
            if ($field === 'inLanguage') return MarketI18n::HREFLANG[$lang] ?? $lang;
            if (!in_array($field, ['name','text','description','headline','alternateName','caption'], true)) return $node;
            $key = self::clean($node);
            return self::lookup($key, $map) ?? $rich[$plain($key)] ?? $node;
        };
        $out = json_encode($walk($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
        return is_string($out) ? $out : $raw;
    }

    private static function clean(string $value): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $value));
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_NOQUOTES, 'UTF-8');
    }
}
