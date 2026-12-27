<?php

namespace App\Izvestai;

use App\Models\Document;
use App\Models\Firm;
use App\Models\Partner;
use App\Moduli\Naplata;
use App\Moduli\Vidovi;
use App\Support\Money;

final class Partneri
{
    public static function starosna(Firm $f, array $p): Opis
    {
        $g = Naplata::GRUPI;
        $k = [['partner', 'Партнер'], ['total', 'Вкупно', 'money']];
        foreach ($g as $x => $l) {
            $k[] = [$x, $l, 'money'];
        }
        $z = array_fill_keys(array_merge(['total'], array_keys($g)), 0);
        $r = [];
        foreach (Naplata::starosna($f, $p['side'], $p['date']) as $x) {
            $red = ['total' => $x['total']] + $x['groups'];
            foreach ($red as $i => $c) {
                $z[$i] += $c;
            }
            $r[] = ['partner' => $x['partner'], '_partner' => $x['partner_id']] + array_map(Money::out(...), $red);
        }

        return (new Opis('Старосна структура — '.($p['side'] === 'payable' ? 'обврски' : 'побарувања')))->del($k, $r, ['partner' => 'Вкупно'] + array_map(Money::out(...), $z))
            ->zabeleska('По отворени ставки, според рокот на доспевање. Минус = уплата што не е врзана за фактура.');
    }

    public static function otvoreni(Firm $f, array $p): Opis
    {
        $z = $p['side'] === 'payable' ? -1 : 1;
        $r = [];
        $vk = 0;
        $posl = null;
        foreach (Naplata::otvoreni($f, $p['side'], $p['partner_id'] ? (int) $p['partner_id'] : null) as $x) {
            if ($posl !== $x->partner_id) {
                $r[] = ['_b' => 1, 'doc' => $x->partner];
                $posl = $x->partner_id;
            }
            $vk += $z * $x->ostatok;
            $r[] = ['konto' => $x->code, 'doc' => $x->doc_number, 'date' => substr((string) ($x->doc_date ?: $x->date), 0, 10), 'due' => $x->dospeva, 'nalog' => "{$x->vid}-{$x->number}/{$x->year}", 'iznos' => Money::out($z * $x->iznos), 'ost' => Money::out($z * $x->ostatok), '_line' => $x->id];
        }

        return (new Opis('Отворени ставки — '.($p['side'] === 'payable' ? 'обврски' : 'побарувања')))->del([['doc', 'Документ'], ['konto', 'Конто'], ['date', 'Датум', 'date'], ['due', 'Доспева', 'date'], ['nalog', 'Налог'], ['iznos', 'Износ', 'money'], ['ost', 'Отворено', 'money']], $r, ['doc' => 'Вкупно', 'ost' => Money::out($vk)]);
    }

    private static function red(array $stavki, string $naDen, int $z): array
    {
        return array_map(fn ($x) => ['doc' => $x->doc_number, 'date' => substr((string) ($x->doc_date ?: $x->date), 0, 10), 'due' => $x->dospeva,
            'kasni' => max(0, (int) round((strtotime($naDen) - strtotime($x->dospeva)) / 86400)), 'iznos' => Money::out($z * $x->iznos), 'ost' => Money::out($z * $x->ostatok)], $stavki);
    }

    public static function ios(Firm $f, array $p): Opis
    {
        $par = Partner::where('firm_id', $f->id)->findOrFail($p['partner_id']);
        $z = $p['side'] === 'payable' ? -1 : 1;
        $s = array_values(array_filter(Naplata::otvoreni($f, $p['side'], $par->id), fn ($x) => substr((string) $x->date, 0, 10) <= $p['date']));
        $vk = $z * array_sum(array_column($s, 'ostatok'));
        $strana = $p['side'] === 'payable' ? 'наша обврска' : 'наше побарување';

        return (new Opis('Извод на отворени ставки (ИОС)', 'на ден '.date('d.m.Y', strtotime($p['date']))))
            ->del([['doc', 'Документ'], ['date', 'Датум', 'date'], ['due', 'Доспева', 'date'], ['iznos', 'Износ', 'money'], ['ost', 'Отворено', 'money']], self::red($s, $p['date'], $z), ['doc' => 'Вкупно', 'ost' => Money::out($vk)], null,
                ["До: {$par->name}", trim("{$par->address} {$par->city}"), $par->tax_id ? "ЕДБ: {$par->tax_id}" : '', "Во нашите деловни книги, {$strana} кон вас изнесува ".number_format($vk / 100, 2, ',', '.').' денари, според следните отворени ставки:'])
            ->zabeleska('Ве молиме салдото да го потврдите или оспорите во рок од 8 дена. Ако не добиеме одговор, ќе сметаме дека состојбата е усогласена.')
            ->zabeleska('☐ Салдото е усогласено     ☐ Салдото го оспоруваме, во износ од ____________________ денари, поради: ____________________')
            ->potpisi('За доверителот', 'За должникот');
    }

    public static function opomena(Firm $f, array $p): Opis
    {
        $par = Partner::where('firm_id', $f->id)->findOrFail($p['partner_id']);
        $s = array_values(array_filter(Naplata::otvoreni($f, 'receivable', $par->id), fn ($x) => $x->dospeva < $p['date'] || $x->ostatok < 0));
        $vk = array_sum(array_column($s, 'ostatok'));

        return (new Opis('Опомена пред тужба', date('d.m.Y', strtotime($p['date']))))
            ->del([['doc', 'Фактура'], ['date', 'Датум', 'date'], ['due', 'Доспеала', 'date'], ['kasni', 'Дена доцни', 'int'], ['iznos', 'Износ', 'money'], ['ost', 'Долг', 'money']], self::red($s, $p['date'], 1), ['doc' => 'Вкупен долг', 'ost' => Money::out($vk)], null,
                ["До: {$par->name}", trim("{$par->address} {$par->city}"), 'Со преглед на нашата евиденција утврдивме дека ги немате платено следните доспеани фактури:'])
            ->zabeleska("Ве повикуваме долгот да го платите во рок од {$p['days']} дена од приемот на оваа опомена. Во спротивно ќе бидеме принудени наплатата да ја бараме по судски пат, со казнена камата и трошоци.")
            ->zabeleska('Доколку долгот е платен во меѓувреме, сметајте ја опомената за неважечка.')->potpisi('За доверителот');
    }

    public static function kamata(Firm $f, array $p): Opis
    {
        $k = Naplata::kamata($f, (int) $p['partner_id'], $p['from'], $p['to']);

        return (new Opis('Пресметка на казнена камата'))->del([['doc_number', 'Фактура'], ['due_date', 'Доспеала', 'date'], ['from', 'Од', 'date'], ['to', 'До', 'date'], ['days', 'Дена', 'int'], ['principal', 'Главнина', 'money'], ['interest', 'Камата', 'money']],
            array_map(fn ($r) => ['principal' => Money::out($r['principal']), 'interest' => Money::out($r['interest'])] + $r, $k['rows']), ['doc_number' => 'Вкупно', 'interest' => Money::out($k['total'])])
            ->zabeleska('Проста камата на денови, со стапките од „Поставки → Параметри“ (kamata.kaznena).');
    }

    public static function dokument(Firm $f, array $p): Opis
    {
        $d = Document::where('firm_id', $f->id)->with(['rows.account', 'rows.partner', 'rows.taxCode', 'partner', 'entry.type'])->findOrFail($p['id']);
        $z = Vidovi::grupa($d->kind);
        $k = [['opis', 'Опис'], ['konto', 'Конто']];
        $k = array_merge($k, match ($z) {
            'presmetki' => [['partner', 'Партнер'], ['d', 'Должи', 'money'], ['p', 'Побарува', 'money']],
            'zaliha'    => [['cost', 'Набавна вредност', 'money'], ['shelf', 'По малопродажна цена', 'money'], ['shelf_vat', 'Вкалкулиран ДДВ', 'money'], ['base', 'Приход без ДДВ', 'money'], ['vat', 'ДДВ', 'money']],
            default     => [['sifra', 'ДДВ шифра'], ['base', 'Основа', 'money'], ['vat', 'ДДВ', 'money'], ['total', 'Вкупно', 'money']],
        });
        $r = $d->rows->map(fn ($x) => ['opis' => $x->description ?: Vidovi::STAVKI[$x->code] ?? '', 'konto' => $x->account?->code, 'partner' => $x->partner?->name ?? $d->partner?->name, 'sifra' => $x->taxCode?->code,
            'base' => (float) $x->base, 'vat' => (float) $x->vat, 'total' => (float) $x->base + (float) $x->vat, 'cost' => (float) $x->cost, 'shelf' => (float) $x->shelf, 'shelf_vat' => (float) $x->shelf_vat,
            'd' => $x->side === 'D' ? (float) $x->base : null, 'p' => $x->side === 'P' ? (float) $x->base : null])->all();
        $zb = ['opis' => 'Вкупно'];
        foreach ($k as [$key, , ]) {
            if (in_array($key, ['base', 'vat', 'total', 'cost', 'shelf', 'shelf_vat', 'd', 'p'], true)) {
                $zb[$key] = Money::out(array_sum(array_map(fn ($x) => Money::cents($x[$key] ?? 0), $r)));
            }
        }
        $o = new Opis(Vidovi::label($d->kind).' '.$d->number, date('d.m.Y', strtotime($d->date)).($d->description ? ' · '.$d->description : ''));
        $o->del($k, $r, $zb, null, array_values(array_filter([$d->partner ? "Партнер: {$d->partner->name}".($d->partner->tax_id ? ", ЕДБ {$d->partner->tax_id}" : '') : null, $d->currency !== 'MKD' ? "Валута: {$d->currency}, курс ".rtrim(rtrim($d->rate, '0'), '.') : null, $d->entry ? 'Прокнижен: '.$d->entry->label() : 'Непрокнижен'])));
        if ($z === 'presmetki') {
            $o->zabeleska('Со потпишување на оваа изјава страните се согласни меѓусебните побарувања и обврски да се затворат во наведениот износ.')->potpisi('За првата страна', 'За втората страна');
        }

        return $o;
    }
}
