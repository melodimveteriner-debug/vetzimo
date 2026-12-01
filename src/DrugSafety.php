<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use RuntimeException;

/**
 * İlaç güvenliği: türe özgü kontrendikasyon, ırk (MDR1), yaş, gebelik, kronik hastalık,
 * alerji ve aynı dönemdeki diğer ilaçlarla etkileşim. Kurallar public/drug-safety.json'dadır.
 * "block" ve "warn" düzeyindeki uyarılar yazılı gerekçe (en az 10 karakter) olmadan kaydedilemez.
 */
final class DrugSafety
{
    public const MIN_REASON = 10;
    public const WINDOW_DAYS = 14;
    private static ?array $data = null;

    public static function data(): array
    {
        if (self::$data === null) {
            $raw = file_get_contents(dirname(__DIR__).'/public/drug-safety.json');
            self::$data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        }
        return self::$data;
    }

    public static function fold(string $s): string
    {
        $s = mb_strtolower(strtr($s, ['I' => 'ı', 'İ' => 'i']), 'UTF-8');
        return strtr($s, ['ı' => 'i', 'ş' => 's', 'ğ' => 'g', 'ü' => 'u', 'ö' => 'o', 'ç' => 'c', 'â' => 'a', 'î' => 'i', 'û' => 'u']);
    }

    private static function has(string $text, string $needle): bool
    {
        $needle = self::fold($needle);
        if ($needle === '') return false;
        return (bool)preg_match('/(^|[^a-z0-9])'.preg_quote($needle, '/').'/u', $text);
    }

    /** Metindeki ilaçları bulur: [anahtar => sınıflar]. */
    public static function identify(string $text): array
    {
        $text = self::fold($text);
        if (trim($text) === '') return [];
        $out = [];
        foreach (self::data()['drugs'] ?? [] as $key => $drug) {
            foreach (array_merge([$key], $drug['names'] ?? []) as $name) {
                if (self::has($text, (string)$name)) { $out[$key] = $drug['classes'] ?? []; break; }
            }
        }
        return $out;
    }

    private static function tags(array $drugs): array
    {
        $tags = [];
        foreach ($drugs as $key => $classes) { $tags[$key] = true; foreach ($classes as $c) $tags[$c] = true; }
        return $tags;
    }

    private static function label(string $key): string
    {
        $names = self::data()['drugs'][$key]['names'] ?? [];
        return (string)($names[0] ?? $key);
    }

    private static function months(?string $birth, string $today): ?int
    {
        if (!$birth || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $birth)) return null;
        $a = new \DateTimeImmutable($birth); $b = new \DateTimeImmutable($today);
        if ($a > $b) return null;
        $d = $a->diff($b);
        return $d->y * 12 + $d->m;
    }

    /**
     * @param array $patient species, breed, birth, allergies, chronic
     * @param list<array{drug:string,date?:string,id?:string}> $others aynı hastanın diğer ilaçları
     * @return list<array{level:string,kind:string,msg:string}>
     */
    public static function check(string $drugText, array $patient, array $others, bool $pregnant, string $today): array
    {
        $drugs = self::identify($drugText);
        $warnings = [];
        $add = static function (string $level, string $kind, string $msg) use (&$warnings): void {
            foreach ($warnings as $w) if ($w['msg'] === $msg) return;
            $warnings[] = ['level' => $level, 'kind' => $kind, 'msg' => $msg];
        };
        $tags = self::tags($drugs);
        $data = self::data();
        $species = (string)($patient['species'] ?? '');
        $breed = self::fold((string)($patient['breed'] ?? ''));

        // Alerji: ilaç adı, ilaç sınıfı veya çapraz reaksiyon
        $allergyText = (string)($patient['allergies'] ?? '');
        if (trim($allergyText) !== '') {
            foreach (preg_split('/[,;\n\/]+/u', $allergyText) as $token) {
                $t = self::fold(trim($token));
                if (mb_strlen($t) < 3) continue;
                $hitClasses = [];
                foreach ($data['allergyClasses'] ?? [] as $word => $classes) if (str_contains($t, self::fold($word))) $hitClasses = array_merge($hitClasses, $classes);
                $allergyDrugs = self::identify($t);
                foreach ($allergyDrugs as $k => $cls) {
                    if (isset($drugs[$k])) $add('block', 'allergy', sprintf('Hastanın kayıtlı alerjisi var: “%s”. Bu ilaç (%s) aynı etken maddeyi içeriyor.', trim($token), self::label($k)));
                    foreach ($cls as $c) if ($c !== 'betalactam') $hitClasses[] = $c;
                }
                foreach (array_unique($hitClasses) as $c) {
                    if (isset($tags[$c])) $add('block', 'allergy', sprintf('Hastanın kayıtlı alerjisi var: “%s”. Yazılan ilaç aynı ilaç grubunda.', trim($token)));
                    foreach ($data['crossReactive'][$c] ?? [] as $cross) {
                        if (isset($tags[$cross])) $add('warn', 'allergy', sprintf('“%s” alerjisi olan hastada bu ilaç grubunda çapraz reaksiyon görülebilir.', trim($token)));
                    }
                }
            }
        }
        if (!$drugs) return $warnings;

        foreach ($data['species'] ?? [] as $r) {
            if (isset($tags[$r['match']]) && in_array($species, $r['species'], true)) $add($r['level'], 'species', $r['msg']);
        }
        if ($breed !== '') {
            foreach ($data['breeds'] ?? [] as $r) {
                if (!isset($tags[$r['match']]) || $species === 'Kedi') continue;
                foreach ($r['breeds'] as $b) if (str_contains($breed, self::fold($b))) { $add($r['level'], 'breed', $r['msg']); break; }
            }
        }
        $months = self::months($patient['birth'] ?? null, $today);
        if ($months !== null) {
            foreach ($data['age'] ?? [] as $r) {
                if (isset($tags[$r['match']]) && in_array($species, $r['species'], true) && $months < $r['underMonths']) $add($r['level'], 'age', $r['msg']);
            }
        }
        if ($pregnant) foreach ($data['pregnancy'] ?? [] as $r) if (isset($tags[$r['match']])) $add($r['level'], 'pregnancy', 'Hasta gebelik takibinde. '.$r['msg']);
        $chronic = self::fold((string)($patient['chronic'] ?? '').' '.(string)($patient['warning'] ?? ''));
        if (trim($chronic) !== '') {
            foreach ($data['chronic'] ?? [] as $r) {
                if (!isset($tags[$r['match']])) continue;
                foreach ($r['terms'] as $term) if (str_contains($chronic, self::fold($term))) { $add($r['level'], 'chronic', $r['msg']); break; }
            }
        }
        // Etkileşim: aynı dönemdeki diğer ilaçlar (aynı ilacın tekrarı etkileşim sayılmaz)
        foreach ($others as $other) {
            $otherDrugs = array_diff_key(self::identify((string)($other['drug'] ?? '')), $drugs);
            if (!$otherDrugs) continue;
            $otherTags = self::tags($otherDrugs);
            $names = implode(', ', array_map([self::class, 'label'], array_keys($otherDrugs)));
            foreach ($data['pairs'] ?? [] as $r) {
                if ((isset($tags[$r['a']]) && isset($otherTags[$r['b']])) || (isset($tags[$r['b']]) && isset($otherTags[$r['a']]))) {
                    $add($r['level'], 'interaction', sprintf('Etkileşim (%s%s): %s', $names, !empty($other['date']) ? ' · '.$other['date'] : '', $r['msg']));
                }
            }
        }
        return $warnings;
    }

    public static function blocking(array $warnings): array
    {
        return array_values(array_filter($warnings, static fn($w) => in_array($w['level'], ['block', 'warn'], true)));
    }

    /** Aynı hastanın son WINDOW_DAYS gün içindeki (veya hâlâ süren) diğer ilaçları. */
    public static function others(object $state, string $patient, string $exceptId, string $today): array
    {
        $from = (new \DateTimeImmutable($today))->modify('-'.self::WINDOW_DAYS.' days')->format('Y-m-d');
        $out = [];
        foreach ($state->prescriptions ?? [] as $p) {
            if (($p->patient ?? '') !== $patient || ($p->id ?? '') === $exceptId) continue;
            $date = substr((string)($p->date ?? ''), 0, 10);
            if ($date === '' || $date < $from || $date > $today) continue;
            $out[] = ['drug' => trim(($p->drug ?? '').' '.($p->product ?? '')), 'date' => $date, 'id' => $p->id ?? ''];
        }
        return $out;
    }

    public static function patientInfo(?object $p): array
    {
        if (!$p) return [];
        return ['species' => $p->species ?? '', 'breed' => $p->breed ?? '', 'birth' => $p->birth ?? '', 'allergies' => $p->allergies ?? '', 'chronic' => $p->chronic ?? '', 'warning' => $p->warning ?? ''];
    }

    public static function drugText(object $row, array $productNames): string
    {
        return trim(($row->drug ?? '').' '.($productNames[$row->product ?? ''] ?? ''));
    }

    /**
     * Kayıt doğrulaması: değişen reçetelerde engelleyen uyarı varsa yazılı gerekçe zorunlu.
     * Uyarılar ve gerekçeyi kim/ne zaman girdiği kayda yazılır (denetim izi).
     */
    public static function enforce(object $next, array $priorById, array $actor, callable $pregnantLookup, int $now): void
    {
        $today = (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('Y-m-d');
        $patients = []; foreach ($next->patients ?? [] as $p) $patients[$p->id] = $p;
        $products = []; foreach ($next->products ?? [] as $p) $products[$p->id] = (string)($p->name ?? '');
        $pregnantIds = null;
        foreach ($next->prescriptions ?? [] as $row) {
            $prior = $priorById[$row->id] ?? null;
            $text = self::drugText($row, $products);
            $same = $prior && self::drugText($prior, $products) === $text && ($prior->patient ?? '') === ($row->patient ?? '')
                && trim((string)($prior->safetyOverride ?? '')) === trim((string)($row->safetyOverride ?? ''));
            if ($same) continue;
            $patient = $patients[$row->patient ?? ''] ?? null;
            if ($pregnantIds === null) $pregnantIds = $pregnantLookup();
            $warnings = self::check($text, self::patientInfo($patient), self::others($next, (string)($row->patient ?? ''), (string)$row->id, $today), isset($pregnantIds[$row->patient ?? '']), $today);
            $blocking = self::blocking($warnings);
            $row->safetyWarnings = $warnings ? implode("\n", array_map(static fn($w) => ($w['level'] === 'block' ? '⛔ ' : ($w['level'] === 'warn' ? '⚠ ' : 'ℹ ')).$w['msg'], $warnings)) : '';
            if (!$blocking) { $row->safetyOverride = ''; $row->safetyOverrideBy = ''; continue; }
            $reason = trim((string)($row->safetyOverride ?? ''));
            if (mb_strlen($reason) < self::MIN_REASON) {
                throw new RuntimeException('İlaç güvenliği uyarısı: '.$blocking[0]['msg'].' Devam etmek için “Uyarıya rağmen devam gerekçesi” alanına yazılı gerekçe girin.', 422);
            }
            if (!$prior || trim((string)($prior->safetyOverride ?? '')) !== $reason || empty($row->safetyOverrideBy)) {
                $row->safetyOverrideBy = trim(((string)($actor['name'] ?? '') !== '' ? $actor['name'] : ($actor['identifier'] ?? 'Personel')).' · '.(new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('d.m.Y H:i'));
            }
        }
    }
}
