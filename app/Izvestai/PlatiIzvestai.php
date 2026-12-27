<?php

namespace App\Izvestai;

use App\Models\Firm;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Support\Money;

final class PlatiIzvestai
{
    private static function plata(Firm $f, array $p): Payroll
    {
        return Payroll::where('firm_id', $f->id)->with('rows.employee')->findOrFail($p['id']);
    }

    private const POLINJA = ['gross' => 'Бруто', 'pio' => 'ПИО', 'health' => 'Здравство', 'health_extra' => 'Доп. здравство', 'unemployment' => 'Невработеност', 'allowance' => 'Ослободување', 'tax_base' => 'Основа за данок', 'tax' => 'Данок', 'net' => 'Нето', 'deductions' => 'Одбивки', 'payable' => 'За исплата'];

    public static function rekapitular(Firm $f, array $p): Opis
    {
        $pl = self::plata($f, $p);
        $k = [['name', 'Вработен'], ['cas', 'Часови', 'int']];
        foreach (self::POLINJA as $x => $l) {
            $k[] = [$x, $l, 'int'];
        }
        $z = ['name' => 'Вкупно'];
        foreach (self::POLINJA as $x => $l) {
            $z[$x] = Money::out($pl->rows->sum(fn ($i) => Money::cents($i->{$x})));
        }
        $o = (new Opis(sprintf('Рекапитулар на плата %02d/%d', $pl->month, $pl->year)))->del($k, $pl->rows->sortBy('employee.name')->map(fn ($i) => ['name' => $i->employee->name, 'cas' => (float) $i->hours_work + (float) $i->hours_vacation + (float) $i->hours_sick] + array_map(fn ($x) => (float) $i->{$x}, array_combine(array_keys(self::POLINJA), array_keys(self::POLINJA))))->all(), $z);
        $dop = $pl->rows->sum(fn ($i) => (float) $i->top_up);
        if ($dop > 0) {
            $o->zabeleska('Доплата на придонеси до најниската основица (на товар на фирмата): '.number_format($dop, 0, ',', '.').' ден.');
        }

        return $o->potpisi('Составил', 'Одобрил');
    }

    public static function listici(Firm $f, array $p): Opis
    {
        $pl = self::plata($f, $p);
        $o = new Opis(sprintf('Пресметка на плата за %02d/%d', $pl->month, $pl->year));
        $par = $pl->params ?? [];
        $st = fn (string $k) => rtrim(rtrim(number_format((float) ($par[$k] ?? 0), 2, ',', ''), '0'), ',').' %';
        foreach ($pl->rows->sortBy('employee.name')->values() as $n => $i) {
            $e = $i->employee;
            $x = ['Матичен број' => $e->embg, 'Работно место' => $e->position, 'Редовни часови' => (float) $i->hours_work];
            foreach (['hours_vacation' => 'Годишен одмор (часови)', 'hours_sick' => 'Боледување (часови)', 'hours_overtime' => 'Прекувремени часови', 'hours_unpaid' => 'Неплатени часови', 'bonus' => 'Додаток'] as $k => $l) {
                (float) $i->{$k} != 0 && $x[$l] = (float) $i->{$k};
            }
            $x += ['Бруто плата' => (float) $i->gross, 'Придонес за ПИО '.$st('plata.pio') => (float) $i->pio, 'Здравствено осигурување '.$st('plata.zdravstvo') => (float) $i->health, 'Дополнително здравствено '.$st('plata.dop_zdravstvo') => (float) $i->health_extra,
                'Осигурување од невработеност '.$st('plata.vrabotuvanje') => (float) $i->unemployment, 'Лично ослободување' => (float) $i->allowance, 'Основа за данок' => (float) $i->tax_base, 'Персонален данок '.$st('plata.danok') => (float) $i->tax, 'Нето плата' => (float) $i->net];
            (float) $i->deductions != 0 && $x['Одбивки'.($i->deduction_note ? " ({$i->deduction_note})" : '')] = (float) $i->deductions;
            $x['За исплата'] = (float) $i->payable;
            $x['Сметка'] = trim("{$e->bank_account} {$e->bank}");
            $o->podatoci(array_filter($x, fn ($v) => $v !== null && $v !== ''), $e->name, $n > 0, [], ['Примил', 'Работодавач']);
        }

        return $o;
    }

    public static function isplata(Firm $f, array $p): Opis
    {
        $pl = self::plata($f, $p);

        return (new Opis(sprintf('Список за исплата на плата %02d/%d', $pl->month, $pl->year)))->del([['name', 'Вработен'], ['smetka', 'Трансакциска сметка'], ['bank', 'Банка'], ['iznos', 'За исплата', 'money']],
            $pl->rows->sortBy('employee.name')->map(fn ($i) => ['name' => $i->employee->name, 'smetka' => $i->employee->bank_account, 'bank' => $i->employee->bank, 'iznos' => (float) $i->payable])->all(), ['name' => 'Вкупно', 'iznos' => Money::out($pl->rows->sum(fn ($i) => Money::cents($i->payable)))]);
    }

    /** По вработен за годината — подлога за потврда за доход и годишната даночна пријава. */
    public static function godishen(Firm $f, array $p): Opis
    {
        $x = PayrollItem::whereHas('payroll', fn ($q) => $q->where('firm_id', $f->id)->where('year', $p['year'])->where('status', 'posted'))->with('employee')->get()->groupBy('employee_id');
        $pol = ['gross' => 'Бруто', 'pridonesi' => 'Придонеси', 'allowance' => 'Ослободување', 'tax' => 'Данок', 'net' => 'Нето', 'payable' => 'Исплатено'];
        $c = fn ($i, $k) => $k === 'pridonesi' ? Money::cents($i->pio) + Money::cents($i->health) + Money::cents($i->health_extra) + Money::cents($i->unemployment) : Money::cents($i->{$k});
        $z = array_fill_keys(array_keys($pol), 0);
        $r = [];
        foreach ($x as $g) {
            $red = ['name' => $g[0]->employee->name, 'embg' => $g[0]->employee->embg, 'm' => $g->count()];
            foreach ($pol as $k => $l) {
                $s = $g->sum(fn ($i) => $c($i, $k));
                $z[$k] += $s;
                $red[$k] = Money::out($s);
            }
            $r[] = $red;
        }
        usort($r, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return (new Opis('Годишен преглед на плати по вработен'))->del(array_merge([['name', 'Вработен'], ['embg', 'ЕМБГ'], ['m', 'Месеци', 'int']], array_map(fn ($k, $l) => [$k, $l, 'money'], array_keys($pol), $pol)), $r, ['name' => 'Вкупно'] + array_map(Money::out(...), $z));
    }
}
