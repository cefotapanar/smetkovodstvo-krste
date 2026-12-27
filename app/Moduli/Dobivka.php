<?php

namespace App\Moduli;

use App\Models\DepreciationLine;
use App\Models\Firm;
use App\Support\Money;

/** Данок на добивка: предлог-вредности за ДБ и ДБ-ВП од книгите. Секое поле човекот може да го смени. */
final class Dobivka
{
    /** @return array<string, int|float> */
    public static function polinja(Firm $firm, string $form, int $year): array
    {
        $kraj = "$year-12-31";
        $bu = collect(Obrasci::presmetaj($firm, 'bu', $year, '', false)['fields'])->pluck('value', 'field');
        $prihod = $bu['201'] + $bu['223'] + $bu['244'];
        $salda = Obrasci::salda($firm, $year, true);
        $debit = function (string $p) use ($salda) {
            $c = 0;
            foreach ($salda as $k => $s) {
                $c += str_starts_with((string) $k, $p) ? $s : 0;
            }

            return $c / 100;
        };
        // Аконтациите се на 133; додека данокот не е книжен, салдото е платеното во годината.
        $akontacii = self::akontacii($firm, $year) / 100;

        if ($form === 'dbvp') {
            $s = Params::num('dbvp.danok', $kraj);

            return ['02' => $bu['201'], '03' => $bu['223'], '04' => $bu['244'], '05' => $s, '06' => round($prihod * $s / 100), '07' => $akontacii];
        }

        return [
            '01' => $bu['250'] - $bu['251'],
            '14' => $debit('464'),
            '15' => round($debit('444') * Params::num('db.reprezentacija', $kraj) / 100),
            '22' => $debit('468'),
            '25' => $debit('466'),
            '30' => self::visokaAmortizacija($firm, $year) / 100,
            '57' => $akontacii,
            '65' => $prihod,
        ];
    }

    /** Амортизација над даночно признаената — по средство, само каде сметководствената е поголема. */
    public static function visokaAmortizacija(Firm $firm, int $year): int
    {
        $po = [];
        foreach (DepreciationLine::whereHas('run', fn ($q) => $q->where('firm_id', $firm->id)->whereIn('status', ['posted', 'disposal'])->whereBetween('date_to', ["$year-01-01", "$year-12-31"]))->get() as $l) {
            $po[$l->fixed_asset_id] = ($po[$l->fixed_asset_id] ?? 0) + Money::cents($l->amount) - Money::cents($l->tax_amount);
        }

        return array_sum(array_filter($po, fn ($x) => $x > 0));
    }

    /** Платени аконтации во годината: должи на 133 без почетната состојба. */
    public static function akontacii(Firm $firm, int $year): int
    {
        $r = \Illuminate\Support\Facades\DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')->join('journal_types as t', 't.id', '=', 'e.journal_type_id')
            ->where('e.firm_id', $firm->id)->where('e.status', 'posted')->where('e.year', $year)->where('t.is_opening', false)
            ->where('a.code', 'like', '133%')->sum('l.debit');

        return Money::cents($r);
    }

    /** Месечна аконтација: лански данок ÷ 12 × коефициент. */
    public static function mesecna(Firm $firm, int $year): array
    {
        $lani = collect(Obrasci::presmetaj($firm, 'db', $year - 1, '', false)['fields'])->pluck('value', 'field')['56'] ?? 0;
        $k = Params::num('dobivka.koef_akontacija', "$year-12-31");

        return ['tax_last_year' => $lani, 'coefficient' => $k, 'monthly' => (int) round($lani / 12 * (1 + $k / 100))];
    }
}
