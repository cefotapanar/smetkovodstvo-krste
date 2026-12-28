<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * Препишано од Управник КРСТЕ (`App\Support\Transliterator`) — исто правило, за да се
 * наоѓа исто во двете програми. Во апликацијата: `ui/pismo.py`.
 *
 * Нормализира текст за пребарување: сè на мали букви и латиницата
 * мапирана во кирилица, така што "Makedonija", "makedonija" и
 * "Македонија" даваат идентичен резултат.
 *
 * Истата функција се применува и при зачувување (полнење на *_search
 * колоните) и при пребарување (нормализирање на барањето), па
 * споредбата со LIKE работи во двете насоки.
 */
class Transliterator
{
    /**
     * Подредено: повеќезнаковните секвенци ОД ПРВО (најдолги најнапред),
     * за да не се "изеде" на пр. "s" пред "sh".
     */
    private const MAP = [
        // дигрaфи / специјални
        'dzh' => 'џ', 'dz' => 'ѕ', 'gj' => 'ѓ', 'kj' => 'ќ',
        'lj' => 'љ', 'nj' => 'њ', 'zh' => 'ж', 'ch' => 'ч',
        'sh' => 'ш', 'shch' => 'шч',
        // дијакритици (ако некој внесе со š, č, ž, ǵ, ḱ)
        'ž' => 'ж', 'č' => 'ч', 'š' => 'ш', 'ǵ' => 'ѓ', 'ḱ' => 'ќ',
        'ć' => 'ќ', 'đ' => 'ѓ',
        // единечни
        'a' => 'а', 'b' => 'б', 'v' => 'в', 'g' => 'г', 'd' => 'д',
        'e' => 'е', 'z' => 'з', 'i' => 'и', 'j' => 'ј', 'k' => 'к',
        'l' => 'л', 'm' => 'м', 'n' => 'н', 'o' => 'о', 'p' => 'п',
        'r' => 'р', 's' => 'с', 't' => 'т', 'u' => 'у', 'f' => 'ф',
        'h' => 'х', 'c' => 'ц', 'y' => 'и', 'w' => 'в', 'x' => 'кс', 'q' => 'к',
    ];

    public static function normalize(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $text = mb_strtolower(trim($text), 'UTF-8');

        // collapse multiple spaces
        $text = preg_replace('/\s+/u', ' ', $text);

        // longest keys first so digraphs win over single letters
        $keys = array_keys(self::MAP);
        usort($keys, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        foreach ($keys as $latin) {
            $text = str_replace($latin, self::MAP[$latin], $text);
        }

        return $text;
    }

    /** Вредноста за колоната `search`: сè по што записот се бара, во едно писмо. */
    public static function kolona(?string ...$delovi): string
    {
        return mb_substr(self::normalize(implode(' ', array_filter($delovi, fn ($d) => $d !== null && $d !== ''))), 0, 600);
    }

    /**
     * За текст БЕЗ колона `search` (опис, цел на дознака…): се бара како што е
     * искуцано и преведено на кирилица. „Kirija“ ја наоѓа „Кирија“; обратно не.
     */
    public static function bara(Builder $w, string $baranje, array $koloni): Builder
    {
        foreach (array_unique([$baranje, self::normalize($baranje)]) as $v) {
            foreach ($koloni as $k) {
                $w->orWhere($k, 'like', "%$v%");
            }
        }

        return $w;
    }
}
