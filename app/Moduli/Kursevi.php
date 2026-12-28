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

    /** Курс што важи на денот: од тој ден или последниот пред него (викенд, празник). */
    public static function za(string $valuta, string $datum): ?float
    {
        if ($valuta === 'MKD') {
            return 1.0;
        }
        $r = ExchangeRate::where('currency', $valuta)->where('date', '<=', $datum)
            ->where('date', '>=', Carbon::parse($datum)->subDays(7)->toDateString())->orderByDesc('date')->value('rate');

        return $r === null ? null : (float) $r;
    }

    /** Денот го нема во листата → се зема од НБРСМ. Паднат сервис не фрла: повикувачот кажува дека нема курс. */
    public static function zaIliPovlechi(string $valuta, string $datum): ?float
    {
        $ima = ExchangeRate::where('currency', $valuta)->where('date', $datum)->exists();
        if (! $ima && $datum <= now()->toDateString()) {
            rescue(fn () => self::povlechi($datum, $datum), report: false);
        }

        return self::za($valuta, $datum);
    }

    public static function povlechi(string $od, string $do): int
    {
        $resp = Http::timeout(25)->get(self::URL, [
            'StartDate' => Carbon::parse($od)->format('d.m.Y'), 'EndDate' => Carbon::parse($do)->format('d.m.Y'), 'format' => 'xml',
        ]);
        if (! $resp->ok()) {
            return 0;
        }

        return self::odXml($resp->body());
    }

    public static function odXml(string $body): int
    {
        $xml = @simplexml_load_string(preg_replace('/encoding="utf-16"/i', 'encoding="UTF-8"', $body, 1));
        $n = 0;
        foreach ($xml->GetExchangeRate ?? [] as $r) {
            $code = trim((string) $r->Oznaka);
            $sreden = (float) str_replace(',', '.', (string) $r->Sreden);
            if ($code === '' || $sreden <= 0) {
                continue;
            }
            ExchangeRate::updateOrCreate(
                ['date' => Carbon::parse((string) $r->Datum)->toDateString(), 'currency' => $code],
                ['rate' => round($sreden / ((int) $r->Nomin ?: 1), 6), 'source' => 'nbrm'],
            );
            $n++;
        }

        return $n;
    }
}
