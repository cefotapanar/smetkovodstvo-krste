<?php

namespace App\Moduli;

use App\Models\ExchangeRate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Курсна листа на НБРМ (среден курс), запишана за 1 единица валута.
 * Сервисот декларира utf-16, а праќа UTF-8 — затоа се поправа декларацијата
 * (научено во ЕРП-от).
 */
final class Kursevi
{
    private const URL = 'https://www.nbrm.mk/KLServiceNOV/GetExchangeRate';

    /** Денот го нема во листата → се зема од НБРСМ. Паднат сервис не фрла: повикувачот кажува дека нема курс. */
    public static function zaIliPovlechi(string $valuta, string $datum): ?float
    {
        if (self::naDen($valuta, $datum) === null) {
            self::pripremi([$datum]);
        }

        return self::naDen($valuta, $datum);
    }

    /**
     * Секој ден од 1 јануари до денес да го има во листата — и деновите кога никој не ја отворил програмата.
     * Нема задача на серверот: го вика секое барање, најмногу еднаш на час (`TouchApiToken`), по пратениот одговор.
     */
    public static function dopolni(): void
    {
        $denovi = [];
        for ($d = now()->startOfYear(); $d->lte(now()); $d = $d->addDay()) {
            $denovi[] = $d->toDateString();
        }
        self::pripremi($denovi);
    }

    /** Од каде е курсот на документот — човекот мора да го гледа, а не да погодува. */
    public static function opis(string $valuta, float $kurs, string $datum): string
    {
        $r = ExchangeRate::where('currency', $valuta)->where('date', $datum)->first();
        $den = date('d.m.Y', strtotime($datum));

        return match (true) {
            $r === null || abs((float) $r->rate - $kurs) >= 0.00005 => 'рачно внесен на документот'.($r ? ' (НБРСМ за '.$den.': '.number_format((float) $r->rate, 4, ',', '').')' : ''),
            $r->source === 'nbrm' => "среден курс на НБРСМ за {$den}",
            default => "од курсната листа за {$den}, рачно внесен",
        };
    }

    /**
     * Курсевите за повеќе денови со ЕДНО барање. По едно барање за секоја фактура преземањето траеше предолго,
     * а со паднат сервис секое чекаше до истек. НБРСМ објавува за секој ден, и за викенд.
     * Веќе запишаното (и рачно внесеното) не се допира.
     *
     * @param  list<string>  $denovi
     */
    public static function pripremi(array $denovi): void
    {
        $denovi = array_values(array_unique(array_filter($denovi, fn ($d) => $d && $d <= now()->toDateString())));
        $ima = ExchangeRate::where('source', 'nbrm')->whereIn('date', $denovi)->distinct()->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all();
        $nema = array_diff($denovi, $ima);
        sort($nema);
        while ($nema) {
            $do = Carbon::parse($nema[0])->addMonths(6)->toDateString();       // 6 месеци ≈ 3 MB
            $del = array_filter($nema, fn ($d) => $d <= $do);
            $nema = array_values(array_diff($nema, $del));
            try {
                self::povlechi(reset($del), end($del), novi: true);
            } catch (\Throwable) {
                return;     // повикувачот кажува за кој ден нема курс
            }
        }
    }

    /** Курс ТОЧНО за денот — документ не смее тивко да земе вчерашен. */
    public static function naDen(string $valuta, string $datum): ?float
    {
        $r = $valuta === 'MKD' ? 1.0 : ExchangeRate::where('currency', $valuta)->where('date', $datum)->value('rate');

        return $r === null ? null : (float) $r;
    }

    public static function povlechi(string $od, string $do, bool $novi = false): int
    {
        $resp = Http::timeout(25)->get(self::URL, [
            'StartDate' => Carbon::parse($od)->format('d.m.Y'), 'EndDate' => Carbon::parse($do)->format('d.m.Y'), 'format' => 'xml',
        ]);
        if (! $resp->ok()) {
            return 0;
        }

        return self::odXml($resp->body(), $novi);
    }

    /** `$novi` — само деновите што ги нема; инаку постоечкиот курс се заменува. */
    public static function odXml(string $body, bool $novi = false): int
    {
        $xml = @simplexml_load_string(preg_replace('/encoding="utf-16"/i', 'encoding="UTF-8"', $body, 1));
        $red = [];
        foreach ($xml->GetExchangeRate ?? [] as $r) {
            $code = trim((string) $r->Oznaka);
            $sreden = (float) str_replace(',', '.', (string) $r->Sreden);
            if ($code === '' || $sreden <= 0) {
                continue;
            }
            $datum = Carbon::parse((string) $r->Datum)->toDateString();
            $red["{$datum}|{$code}"] = ['date' => $datum, 'currency' => $code, 'rate' => round($sreden / ((int) $r->Nomin ?: 1), 6), 'source' => 'nbrm', 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($red, 500) as $d) {
            $novi ? ExchangeRate::insertOrIgnore($d) : ExchangeRate::upsert($d, ['date', 'currency'], ['rate', 'source', 'updated_at']);
        }

        return count($red);
    }
}
