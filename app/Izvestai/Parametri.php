<?php

namespace App\Izvestai;

use App\Models\Account;
use App\Models\Firm;
use App\Models\Partner;
use App\Moduli\Ddv;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Параметрите на извештаите — проверени, со почетни вредности. */
final class Parametri
{
    /** @return array<string, array{0: string, 1: string}> клуч → [натпис, вид за формата] */
    public const OPIS = [
        'from' => ['Од', 'date'], 'to' => ['До', 'date'], 'date' => ['На ден', 'date'], 'year' => ['Година', 'year'], 'period' => ['Период', 'vat_period'],
        'level' => ['Ниво', 'level'], 'account_id' => ['Конто', 'account'], 'partner_id' => ['Партнер', 'partner'], 'side' => ['Страна', 'side'],
        'cash_desk_id' => ['Благајна', 'cash_desk'], 'days' => ['Рок за плаќање (дена)', 'int'], 'id' => ['', 'id'], 'ids' => ['', 'ids'],
    ];

    public static function proveri(array $kluchevi, Request $r, Firm $firm): array
    {
        $own = fn (string $t) => Rule::exists($t, 'id')->where('firm_id', $firm->id);
        $rules = [];
        foreach ($kluchevi as $k) {
            $opt = str_ends_with($k, '?');
            $k = rtrim($k, '?');
            $rules[$k] = array_merge([in_array($k, ['account_id', 'partner_id', 'cash_desk_id', 'id'], true) && ! $opt ? 'required' : 'nullable'], match ($k) {
                'from', 'to', 'date' => ['date_format:Y-m-d'], 'year' => ['integer', 'between:2000,2100'], 'period' => ['string', 'max:10'],
                'level' => [Rule::in(['analytic', 'synthetic', 'group', 'class'])], 'side' => [Rule::in(['receivable', 'payable'])],
                'account_id' => ['integer', $own('accounts')], 'partner_id' => ['integer', $own('partners')], 'cash_desk_id' => ['integer', $own('cash_desks')],
                'days' => ['integer', 'between:0,90'], 'id' => ['integer'], 'ids' => ['string', 'regex:/^\d+(,\d+)*$/'],
            });
        }
        $d = Validator::make($r->query(), $rules, [], array_map(fn ($x) => mb_strtolower($x[0]), self::OPIS))->validate();
        $denes = date('Y-m-d');
        $zad = ['from' => date('Y').'-01-01', 'to' => $denes, 'date' => $denes, 'year' => (int) date('Y'), 'level' => 'analytic', 'side' => 'receivable', 'days' => 8,
            'period' => Ddv::periodZa($firm, $denes)];
        if (! empty($d['from']) && empty($d['to'])) {
            $zad['to'] = substr($d['from'], 0, 4).'-12-31';
        }
        $out = [];
        foreach ($kluchevi as $k) {
            $k = rtrim($k, '?');
            $out[$k] = ($d[$k] ?? null) !== null && $d[$k] !== '' ? $d[$k] : ($zad[$k] ?? null);
        }

        return $out;
    }

    public static function opis(array $p, Firm $firm): string
    {
        $dat = fn ($x) => date('d.m.Y', strtotime($x));
        $o = [];
        if (isset($p['from'], $p['to'])) {
            $o[] = $dat($p['from']).' – '.$dat($p['to']);
        } elseif (isset($p['date'])) {
            $o[] = 'на ден '.$dat($p['date']);
        } elseif (isset($p['year'])) {
            $o[] = "{$p['year']} година";
        } elseif (isset($p['period'])) {
            $o[] = "период {$p['period']}";
        }
        if (! empty($p['account_id'])) {
            $a = Account::where('firm_id', $firm->id)->find($p['account_id']);
            $o[] = "{$a->code} {$a->name}";
        }
        if (! empty($p['partner_id'])) {
            $o[] = Partner::where('firm_id', $firm->id)->find($p['partner_id'])->name;
        }

        return implode(' · ', $o);
    }
}
