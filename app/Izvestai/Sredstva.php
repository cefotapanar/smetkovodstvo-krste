<?php

namespace App\Izvestai;

use App\Models\DepreciationRun;
use App\Models\Firm;
use App\Models\FixedAsset;
use App\Moduli\Amortizacija;
use App\Support\Money;

final class Sredstva
{
    private static function aktivni(Firm $f, string $den, string $vid)
    {
        return FixedAsset::where('firm_id', $f->id)->where('kind', $vid)->where('acquired_at', '<=', $den)->where(fn ($q) => $q->whereNull('disposed_at')->orWhere('disposed_at', '>', $den))->with(['account', 'group'])->orderBy('account_id')->orderBy('inv_no')->get();
    }

    public static function registar(Firm $f, array $p): Opis
    {
        $z = [0, 0, 0];
        $r = [];
        foreach (self::aktivni($f, $p['date'], 'asset')->groupBy(fn ($a) => $a->account->code.' '.$a->account->name) as $k => $x) {
            $g = [0, 0, 0];
            $red = [];
            foreach ($x as $a) {
                [$d] = Amortizacija::dosega($a, $p['date']);
                $c = Money::cents($a->cost);
                $g = [$g[0] + $c, $g[1] + $d, $g[2] + $c - $d];
                $red[] = ['inv' => $a->inv_no, 'name' => $a->name, 'group' => $a->group?->code, 'date' => substr($a->acquired_at, 0, 10), 'use' => $a->in_use_from ? substr($a->in_use_from, 0, 10) : null, 'rate' => (float) $a->rate, 'cost' => Money::out($c), 'acc' => Money::out($d), 'nbv' => Money::out($c - $d)];
            }
            $r[] = ['_b' => 1, 'name' => $k, 'cost' => Money::out($g[0]), 'acc' => Money::out($g[1]), 'nbv' => Money::out($g[2])];
            array_push($r, ...$red);
            $z = [$z[0] + $g[0], $z[1] + $g[1], $z[2] + $g[2]];
        }

        return (new Opis('Регистар на основни средства'))->del([['inv', 'Инв. број'], ['name', 'Назив'], ['group', 'Аморт. група'], ['date', 'Набавено', 'date'], ['use', 'Во употреба', 'date'], ['rate', 'Стапка %', 'pct'], ['cost', 'Набавна', 'money'], ['acc', 'Исправка', 'money'], ['nbv', 'Сегашна', 'money']], $r,
            ['name' => 'Вкупно', 'cost' => Money::out($z[0]), 'acc' => Money::out($z[1]), 'nbv' => Money::out($z[2])]);
    }

    public static function amortizacija(Firm $f, array $p): Opis
    {
        $run = DepreciationRun::where('firm_id', $f->id)->with('rows.asset')->findOrFail($p['id']);

        return (new Opis('Пресметка на амортизација', date('d.m.Y', strtotime($run->date_from)).' – '.date('d.m.Y', strtotime($run->date_to))))
            ->del([['inv', 'Инв. број'], ['name', 'Назив'], ['cost', 'Набавна', 'money'], ['days', 'Дена', 'int'], ['rate', 'Стапка %', 'pct'], ['amount', 'Амортизација', 'money'], ['tax', 'Даночно призната', 'money'], ['razlika', 'Разлика', 'money']],
                $run->rows->map(fn ($l) => ['inv' => $l->asset->inv_no, 'name' => $l->asset->name, 'cost' => (float) $l->asset->cost, 'days' => $l->days, 'rate' => (float) $l->rate, 'amount' => (float) $l->amount, 'tax' => (float) $l->tax_amount, 'razlika' => Money::out(Money::cents($l->amount) - Money::cents($l->tax_amount))])->all(),
                ['name' => 'Вкупно', 'amount' => (float) $run->total, 'tax' => (float) $run->tax_total, 'razlika' => Money::out(Money::cents($run->total) - Money::cents($run->tax_total))]);
    }

    public static function popis(Firm $f, array $p): Opis
    {
        return (new Opis('Пописна листа — основни средства'))->del([['inv', 'Инв. број'], ['name', 'Назив'], ['serial', 'Сериски број'], ['loc', 'Локација'], ['person', 'Задолжен'], ['kol', 'По книги', 'int'], ['naj', 'Најдено'], ['zab', 'Забелешка']],
            self::aktivni($f, $p['date'], 'asset')->map(fn ($a) => ['inv' => $a->inv_no, 'name' => $a->name, 'serial' => $a->serial_no, 'loc' => $a->location, 'person' => $a->person, 'kol' => 1, 'naj' => '', 'zab' => ''])->all())
            ->potpisi('Претседател на комисијата', 'Член', 'Член');
    }

    public static function siten(Firm $f, array $p): Opis
    {
        $x = self::aktivni($f, $p['date'], 'small');

        return (new Opis('Ситен инвентар во употреба'))->del([['inv', 'Инв. број'], ['name', 'Назив'], ['date', 'Набавено', 'date'], ['person', 'Задолжен'], ['loc', 'Локација'], ['cost', 'Вредност', 'money']],
            $x->map(fn ($a) => ['inv' => $a->inv_no, 'name' => $a->name, 'date' => substr($a->acquired_at, 0, 10), 'person' => $a->person, 'loc' => $a->location, 'cost' => (float) $a->cost])->all(), ['name' => 'Вкупно', 'cost' => Money::out($x->sum(fn ($a) => Money::cents($a->cost)))]);
    }

    public static function karton(Firm $f, array $p): Opis
    {
        $a = FixedAsset::where('firm_id', $f->id)->with(['account', 'group', 'partner'])->findOrFail($p['id']);
        [$d, $t] = Amortizacija::dosega($a);
        $dat = fn ($x) => $x ? date('d.m.Y', strtotime($x)) : null;
        $o = (new Opis("Картон на средство {$a->inv_no}", $a->name))->podatoci(['Конто' => $a->account->code.' '.$a->account->name, 'Амортизациона група' => $a->group ? $a->group->code.' '.$a->group->name : null, 'Добавувач' => $a->partner?->name, 'Документ' => $a->doc_number,
            'Набавено' => $dat($a->acquired_at), 'Во употреба од' => $dat($a->in_use_from), 'Набавна вредност' => (float) $a->cost, 'Стапка % (сметководствена / даночна)' => (float) $a->rate.' / '.(float) $a->tax_rate, 'Акумулирана амортизација' => Money::out($d), 'Даночно призната' => Money::out($t),
            'Сегашна вредност' => Money::out(Money::cents($a->cost) - $d), 'Локација' => $a->location, 'Задолжен' => $a->person, 'Сериски број' => $a->serial_no, 'Отуѓено' => $dat($a->disposed_at)]);
        $l = \App\Models\DepreciationLine::where('fixed_asset_id', $a->id)->with('run')->get()->sortBy(fn ($x) => $x->run->date_from);

        return $o->del([['od', 'Од', 'date'], ['do', 'До', 'date'], ['days', 'Дена', 'int'], ['amount', 'Амортизација', 'money'], ['tax', 'Даночна', 'money']], $l->map(fn ($x) => ['od' => substr($x->run->date_from, 0, 10), 'do' => substr($x->run->date_to, 0, 10), 'days' => $x->days, 'amount' => (float) $x->amount, 'tax' => (float) $x->tax_amount])->all(), null, 'Амортизација');
    }
}
