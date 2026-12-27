<?php

namespace App\Izvestai;

use App\Models\Firm;
use App\Models\FixedAsset;
use App\Moduli\Dobivka;
use App\Moduli\Obrasci;

final class Godisna
{
    private static function obrazec(Firm $f, array $p, string $form, bool $lani): Opis
    {
        $x = Obrasci::presmetaj($f, $form, (int) $p['year']);
        $k = [['field', 'АОП'], ['label', 'Позиција'], ['value', 'Тековна година', 'int']];
        $lani && $k[] = ['previous', 'Претходна година', 'int'];
        $o = (new Opis($x['title'], ($form === 'bs' ? 'на ден 31.12.' : 'за ').$p['year'].($form === 'bs' ? '' : ' година').($f->tax_id ? " · ЕДБ {$f->tax_id}" : '').($f->reg_no ? " · ЕМБС {$f->reg_no}" : '')))
            ->del($k, array_map(fn ($r) => ['_b' => $r['source'] === 'sum' ? 1 : null] + $r, $x['fields']));
        foreach ($x['checks'] as $c) {
            $o->zabeleska(($c['ok'] ? '✓ ' : '⚠ ').$c['label'].($c['note'] ? " — {$c['note']}" : ''));
        }

        return $o->zabeleska('Износите се во денари. Поврзувањето на контата со АОП чека потврда од сметководителот.')->potpisi('Составил', 'Законски застапник');
    }

    public static function bs(Firm $f, array $p): Opis { return self::obrazec($f, $p, 'bs', true); }

    public static function bu(Firm $f, array $p): Opis { return self::obrazec($f, $p, 'bu', true); }

    public static function de(Firm $f, array $p): Opis { return self::obrazec($f, $p, 'de', false); }

    public static function db(Firm $f, array $p): Opis { return self::obrazec($f, $p, 'db', false); }

    public static function dbvp(Firm $f, array $p): Opis { return self::obrazec($f, $p, 'dbvp', false); }

    public static function spd(Firm $f, array $p): Opis
    {
        $b = array_column(Obrasci::presmetaj($f, 'bu', (int) $p['year'], '', false)['fields'], 'value', 'field');
        $vk = $b['201'] + $b['223'] + $b['244'];

        return (new Opis('Структура на приходи по дејности (СПД)'))->del([['sifra', 'Шифра по НКД'], ['opis', 'Опис'], ['iznos', 'Приход', 'int']], [['sifra' => $f->activity_code ?: '—', 'opis' => 'Главна приходна шифра', 'iznos' => $vk]], ['opis' => 'Вкупно (АОП 201+223+244)', 'iznos' => $vk])
            ->zabeleska('Целиот приход е ставен на главната дејност. Ако фирмата има приход од други дејности, се дели рачно при внесот во ЦРМ.');
    }

    public static function akontacija(Firm $f, array $p): Opis
    {
        $a = Dobivka::mesecna($f, (int) $p['year']);

        return (new Opis('Месечна аконтација на данок на добивка'))->podatoci(['Пресметан данок за '.($p['year'] - 1) => (float) $a['tax_last_year'], 'Коефициент (раст на цените), %' => (float) $a['coefficient'], 'Месечна аконтација' => (float) $a['monthly']])
            ->zabeleska('Се плаќа до 15-ти во месецот за претходниот. Коефициентот се внесува во „Поставки → Параметри“.');
    }

    /** Белешки: задолжителен дел од финансиските извештаи — рамка пополнета од книгите. */
    public static function beleski(Firm $f, array $p): Opis
    {
        $y = (int) $p['year'];
        $bs = Obrasci::presmetaj($f, 'bs', $y);
        $bu = Obrasci::presmetaj($f, 'bu', $y);
        $golemina = ['micro' => 'микро', 'small' => 'мал', 'medium' => 'среден', 'large' => 'голем'][$f->size] ?? '';
        $k = [['label', 'Позиција'], ['value', (string) $y, 'int'], ['previous', (string) ($y - 1), 'int']];
        $del = fn (array $x, array $polinja) => array_values(array_filter(array_filter($x['fields'], fn ($r) => in_array($r['field'], $polinja, true)), fn ($r) => $r['value'] || $r['previous']));
        $niza = fn (int $a, int $b) => array_map(fn ($i) => sprintf('%03d', $i), range($a, $b));
        $o = new Opis('Белешки кон финансиските извештаи', "за годината што завршува на 31.12.{$y}");
        $o->del([['t', '']], [], null, '1. Општи податоци', ["{$f->name}, {$f->address}. ЕДБ {$f->tax_id}, ЕМБС {$f->reg_no}, шифра на дејност {$f->activity_code}. Според Законот за трговските друштва друштвото е {$golemina} трговец."])
            ->del([['t', '']], [], null, '2. Основа за составување', ['Финансиските извештаи се составени според Законот за трговските друштва, Правилникот за водење сметководство и Меѓународниот стандард за финансиско известување за мали и средни субјекти, објавен во Република Северна Македонија, на принципот на настанување и претпоставка за континуитет.'])
            ->del([['t', '']], [], null, '3. Значајни сметководствени политики', [
                'Недвижностите, постројките и опремата се водат по набавна вредност намалена за акумулираната амортизација. Амортизацијата е праволиниска, од денот кога средството е спремно за употреба.',
                'Залихите се водат по пониската од набавната и нето-продажната вредност; трошокот се утврдува по методот ФИФО. Стоките во продавница се водат по малопродажна цена, со вкалкулиран ДДВ и разлика во цена.',
                'Побарувањата се водат по номинална вредност намалена за исправка на вредноста. Девизните салда се пресметани по средниот курс на НБРСМ на денот на билансот.',
                'Приходите се признаваат кога стоката е испорачана, односно услугата е извршена, по вредност без ДДВ.'])
            ->del($k, $del($bs, $niza(1, 35)), null, '4. Нетековни средства')->del($k, $del($bs, $niza(36, 62)), null, '5. Тековни средства')
            ->del($k, $del($bs, $niza(65, 80)), null, '6. Главнина и резерви')->del($k, $del($bs, $niza(81, 110)), null, '7. Обврски')
            ->del($k, $del($bu, $niza(201, 206)), null, '8. Приходи од работењето')->del($k, $del($bu, $niza(207, 222)), null, '9. Расходи од работењето')
            ->del($k, $del($bu, $niza(223, 245)), null, '10. Финансиски приходи и расходи')->del($k, $del($bu, $niza(246, 258)), null, '11. Резултат и данок');
        if (FixedAsset::where('firm_id', $f->id)->exists()) {
            $s = Sredstva::registar($f, ['date' => "$y-12-31"])->delovi[0];
            $o->del([['name', 'Вид'], ['cost', 'Набавна', 'money'], ['acc', 'Исправка', 'money'], ['nbv', 'Сегашна', 'money']], array_map(fn ($r) => ['_b' => null] + $r, array_filter($s['rows'], fn ($r) => ! empty($r['_b']))), $s['totals'], '12. Недвижности, постројки и опрема');
        }

        return $o->zabeleska('Нацрт составен од програмата — текстот на политиките и дополнителните обелоденувања ги дополнува сметководителот.')->potpisi('Составил', 'Законски застапник');
    }
}
