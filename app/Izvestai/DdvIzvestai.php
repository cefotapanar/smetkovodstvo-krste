<?php

namespace App\Izvestai;

use App\Models\Firm;
use App\Moduli\Ddv;
use App\Moduli\Obrasci;
use App\Support\Money;

final class DdvIzvestai
{
    /** Чл. 52 ЗДДВ: одделни податоци за прометот кон нас и за увозот. Странските и онака се водат во валута, на 221. */
    private const DELOVI = ['zemja' => 'Набавки во земјата', 'stranstvo' => 'Набавки од странство', 'uvoz' => 'Увоз — данок платен на Царина'];

    /** Еден ред по документ, стапките во колони — исти записи како ДДВ-04. */
    private static function kniga(Firm $f, array $p, bool $izlez): Opis
    {
        $rows = Ddv::zapisi($f, $p['from'], $p['to'])->leftJoin('partners as p', 'p.id', '=', 'v.partner_id')->join('journal_types as jt', 'jt.id', '=', 'e.journal_type_id')
            ->where(fn ($q) => $izlez ? $q->where('t.direction', 'out') : $q->whereIn('t.direction', ['in', 'rev']))
            ->orderBy('v.tax_date')->orderBy('e.posting_seq')->orderBy('v.line_no')
            ->get(['v.journal_entry_id', 'v.doc_number', 'v.doc_date', 'v.tax_date', 'v.base', 'v.vat', 'v.partner_id', 'v.description as opis', 'p.name', 'p.tax_id', 'p.country', 't.rate', 't.direction', 't.deductible', 't.in_base', 'e.number', 'e.year', 'jt.code as vid']);
        $kol = [['rb', 'Р.бр.', 'int'], ['tax', 'Датум ДДВ', 'date'], ['doc', 'Документ'], ['ddat', 'Датум', 'date'], ['partner', $izlez ? 'Купувач' : 'Добавувач'], ['edb', 'ЕДБ'], ['vk', 'Вкупно', 'money'], ['o18', 'Осн. 18 %', 'money'], ['d18', 'ДДВ 18 %', 'money'],
            ['o10', 'Осн. 10 %', 'money'], ['d10', 'ДДВ 10 %', 'money'], ['o5', 'Осн. 5 %', 'money'], ['d5', 'ДДВ 5 %', 'money'], ['o0', $izlez ? 'Извоз / ослободено' : 'Без ДДВ', 'money']];
        if (! $izlez) {
            $kol[] = ['bez', 'ДДВ без одбивка', 'money'];
        }
        $kol[] = ['nalog', 'Налог'];
        $po = $z = $zd = [];
        foreach ($rows as $r) {
            $deo = (int) $r->in_base === 27 ? 'uvoz' : ($r->country && $r->country !== 'MK' ? 'stranstvo' : 'zemja');
            $k = $r->journal_entry_id.'|'.$r->doc_number.'|'.$r->partner_id.'|'.$r->direction.($izlez ? '' : "|{$deo}");
            $po[$k] ??= ['tax' => substr($r->tax_date, 0, 10), 'doc' => $r->doc_number, 'ddat' => $r->doc_date ? substr($r->doc_date, 0, 10) : null, 'partner' => ($r->name ?? ($izlez ? 'Малопродажба' : $r->opis ?? '')).($r->direction === 'rev' ? ' (обратно)' : ''), 'edb' => $r->tax_id, 'nalog' => "{$r->vid}-{$r->number}/{$r->year}", '_entry' => $r->journal_entry_id, '_deo' => $deo, 'c' => []];
            $s = (int) $r->rate;
            $b = Money::cents($r->base);
            $v = Money::cents($r->vat);
            $c = &$po[$k]['c'];
            $dodaj = function (string $kl, int $x) use (&$c, &$z, &$zd, $deo) {
                $c[$kl] = ($c[$kl] ?? 0) + $x;
                $zd[$deo][$kl] = ($zd[$deo][$kl] ?? 0) + $x;
                $z[$kl] = ($z[$kl] ?? 0) + $x;
            };
            $dodaj(in_array($s, [18, 10, 5], true) ? "o$s" : 'o0', $b);
            if ($v !== 0) {
                $dodaj(! $izlez && ! $r->deductible ? 'bez' : "d$s", $v);
            }
            $dodaj('vk', $b + ($r->direction === 'rev' ? 0 : $v));
            unset($c);
        }
        $n = 0;
        $out = array_map(function ($x) use (&$n) {
            $c = array_map(Money::out(...), $x['c']);
            unset($x['c']);

            return ['rb' => ++$n] + $x + $c;
        }, $po);

        $o = new Opis($izlez ? 'КИФ — книга на излезни фактури' : 'КУФ — книга на влезни фактури');
        $zbir = fn (array $x, string $t = 'Вкупно') => ['partner' => $t] + array_map(Money::out(...), $x);
        if ($izlez || count($zd) < 2) {
            return $o->del($kol, $out, $zbir($z), $izlez || ! $zd ? null : self::DELOVI[array_key_first($zd)]);
        }
        foreach (array_intersect_key(self::DELOVI, $zd) as $k => $naslov) {
            $n = 0;
            $o->del($kol, array_map(function ($r) use (&$n) {
                return ['rb' => ++$n] + $r;
            }, array_filter($out, fn ($r) => $r['_deo'] === $k)), $zbir($zd[$k]), $naslov);
        }

        return $o->del([['partner', ''], ...array_slice($kol, 6, -1)], [], $zbir($z, 'Сè заедно'));
    }

    public static function kif(Firm $f, array $p): Opis
    {
        return self::kniga($f, $p, true);
    }

    public static function kuf(Firm $f, array $p): Opis
    {
        return self::kniga($f, $p, false);
    }

    public static function ddv04(Firm $f, array $p): Opis
    {
        $o = Obrasci::presmetaj($f, 'ddv04', (int) substr($p['period'], 0, 4), $p['period']);
        [$od, $do] = Ddv::granici($p['period']);

        return (new Opis('ДДВ-04', date('d.m.Y', strtotime($od)).' – '.date('d.m.Y', strtotime($do)).($f->tax_id ? " · {$f->tax_id}" : '')))
            ->del([['field', 'Поле'], ['label', 'Опис'], ['value', 'Износ (без дени)', 'int']], array_map(fn ($x) => ['_b' => in_array($x['field'], ['20', '29', '31'], true) ? 1 : null] + $x, $o['fields']))
            ->zabeleska('Рок: 25 дена по истекот на периодот. Се поднесува електронски на е-Даноци; овде броевите се за препишување и архива.');
    }

    public static function clen32a(Firm $f, array $p): Opis
    {
        [$od, $do] = Ddv::granici($p['period']);
        $r = Ddv::zapisi($f, $od, $do)->leftJoin('partners as p', 'p.id', '=', 'v.partner_id')->where(fn ($q) => $q->where('t.out_base', 11)->orWhereIn('t.out_base', [16, 18]))
            ->orderBy('t.out_base')->orderBy('v.tax_date')->get(['p.name', 'p.tax_id', 'v.doc_number', 'v.tax_date', 'v.base', 'v.vat', 't.out_base'])
            ->map(fn ($x) => ['vid' => (int) $x->out_base === 11 ? 'Извршен' : 'Примен', 'partner' => $x->name, 'edb' => $x->tax_id, 'doc' => $x->doc_number, 'date' => substr($x->tax_date, 0, 10), 'base' => (float) $x->base, 'vat' => (float) $x->vat])->all();

        return (new Opis('Промет по член 32-а од ЗДДВ', $p['period']))->del([['vid', 'Промет'], ['partner', 'Клиент'], ['edb', 'ЕДБ'], ['doc', 'Фактура'], ['date', 'Датум', 'date'], ['base', 'Основа', 'money'], ['vat', 'ДДВ', 'money']], $r);
    }
}
