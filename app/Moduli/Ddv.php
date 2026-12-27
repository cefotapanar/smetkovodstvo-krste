<?php

namespace App\Moduli;

use App\Exceptions\DocumentLocked;
use App\Models\Filing;
use App\Models\Firm;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ДДВ-пријава. Период: „2027-03“ (месец) или „2027-К1“ (тромесечје).
 *
 * Полињата се збир на ДДВ записите од ПРОКНИЖЕНИТЕ налози по датумот на ДДВ —
 * исти редови од кои се КИФ и КУФ, па трите не може да се разидат.
 */
final class Ddv
{
    /** @return array{0: string, 1: string} */
    public static function granici(string $period): array
    {
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $period, $m)) {
            return ["$period-01", date('Y-m-t', strtotime("$period-01"))];
        }
        if (preg_match('/^(\d{4})-К([1-4])$/u', $period, $m)) {
            $od = sprintf('%s-%02d', $m[1], $m[2] * 3 - 2);
            $do = sprintf('%s-%02d-01', $m[1], $m[2] * 3);

            return ["$od-01", date('Y-m-t', strtotime($do))];
        }

        throw ValidationException::withMessages(['period' => 'Периодот е месец (2027-03) или тромесечје (2027-К1).']);
    }

    public static function periodZa(Firm $firm, string $datum): string
    {
        $m = (int) substr($datum, 5, 2);

        return $firm->vat_period === 'month' ? substr($datum, 0, 7) : substr($datum, 0, 4).'-К'.(int) ceil($m / 3);
    }

    /** Кои периоди ги има годината. */
    public static function periodi(Firm $firm, int $year): array
    {
        return $firm->vat_period === 'month' ? array_map(fn ($m) => sprintf('%d-%02d', $year, $m), range(1, 12)) : array_map(fn ($k) => "$year-К$k", range(1, 4));
    }

    public static function zapisi(Firm $firm, string $od, string $do)
    {
        return DB::table('vat_entries as v')->join('journal_entries as e', 'e.id', '=', 'v.journal_entry_id')->join('tax_codes as t', 't.id', '=', 'v.tax_code_id')
            ->where('v.firm_id', $firm->id)->where('e.status', 'posted')->whereBetween('v.tax_date', [$od, $do]);
    }

    /** @return array<string, int> поле → стотинки */
    public static function polinja(Firm $firm, string $period): array
    {
        [$od, $do] = self::granici($period);
        $f = [];
        foreach (self::zapisi($firm, $od, $do)->groupBy('t.id', 't.out_base', 't.out_vat', 't.in_base', 't.in_vat')
            ->selectRaw('t.out_base, t.out_vat, t.in_base, t.in_vat, SUM(v.base) o, SUM(v.vat) d')->get() as $r) {
            foreach (['out_base' => 'o', 'out_vat' => 'd', 'in_base' => 'o', 'in_vat' => 'd'] as $k => $x) {
                if ($r->{$k}) {
                    $p = sprintf('%02d', $r->{$k});
                    $f[$p] = ($f[$p] ?? 0) + Money::cents($r->{$x});
                }
            }
        }

        return $f;
    }

    public static function podnesena(Firm $firm, string $datum): ?Filing
    {
        return Filing::where('firm_id', $firm->id)->where('form', 'ddv04')->where('status', 'posted')
            ->whereIn('period', [substr($datum, 0, 7), substr($datum, 0, 4).'-К'.(int) ceil(((int) substr($datum, 5, 2)) / 3)])->first();
    }

    /** Поднесен период е затворен за ДДВ — задоцнет документ оди во тековниот (или со исправка на пријавата). */
    public static function proveriOtvoren(Firm $firm, string $datum): void
    {
        if ($p = self::podnesena($firm, $datum)) {
            throw ValidationException::withMessages(['tax_date' => "ДДВ-пријавата за {$p->period} е веќе поднесена. Стави датум за ДДВ во тековниот период, или сторнирај ја пријавата за исправка."]);
        }
    }

    /** Ставките на налогот за пријавата: контата на ДДВ за периодот → 2309 или 1309. */
    public static function stavki(Firm $firm, string $period, array $polinja): array
    {
        [$od, $do] = self::granici($period);
        $po = [];
        foreach (self::zapisi($firm, $od, $do)->groupBy('t.id', 't.direction', 't.in_base', 't.deductible')->selectRaw('t.direction, t.in_base, t.deductible, SUM(v.vat) d')->get() as $r) {
            $c = Money::cents($r->d);
            if ($r->direction === 'out') {
                $po['prodazba.ddv'] = ($po['prodazba.ddv'] ?? 0) + $c;
            } elseif ($r->direction === 'rev') {
                $po['nabavka.ddv_obratno_obvrska'] = ($po['nabavka.ddv_obratno_obvrska'] ?? 0) + $c;
                $po['nabavka.ddv_obratno'] = ($po['nabavka.ddv_obratno'] ?? 0) - $c;
            } elseif ($r->deductible) {
                $k = (int) $r->in_base === 27 ? 'nabavka.ddv_uvoz' : 'nabavka.ddv';
                $po[$k] = ($po[$k] ?? 0) - $c;
            }
        }
        $lines = [];
        $neto = 0;
        foreach ($po as $slot => $c) {          // + = обврска (се задолжува за да се затвори)
            [$k, $s] = explode('.', $slot);
            $lines[] = self::red(Konta::id($firm, $k, $s), $c, "ДДВ {$period}");
            $neto += $c;
        }
        // Полето 30 (останати даноци за одбивање) нема свое конто — го покажува разликата, па ја книжи човекот.
        $dolg = ((int) $polinja['20'] - (int) $polinja['29']) * 100;
        $lines[] = self::red(Konta::id($firm, 'ddv', $dolg >= 0 ? 'obvrska' : 'pobaruvanje'), -$dolg, "ДДВ-04 {$period}");
        if (($r = $neto - $dolg) !== 0) {
            $lines[] = self::red(Konta::id($firm, 'ddv', $r > 0 ? 'zaokruzuvanje_prihod' : 'zaokruzuvanje_rashod'), -$r, 'Заокружување на ДДВ-04 во денари');
        }

        return array_values(array_filter($lines, fn ($l) => $l['debit'] !== '0.00' || $l['credit'] !== '0.00'));
    }

    private static function red(int $konto, int $c, string $opis): array
    {
        return ['account_id' => $konto, 'partner_id' => null, 'debit' => Money::db(max($c, 0)), 'credit' => Money::db(max(-$c, 0)), 'description' => $opis];
    }

    /** „Поднесена“: замрзната слика на пријавата + налог за обврската. */
    public static function podnesi(Firm $firm, User $user, string $period, ?string $note): Filing
    {
        return DB::transaction(function () use ($firm, $user, $period, $note) {
            \App\Actions\Ledger\Counters::lock($firm, 'chain');
            [, $do] = self::granici($period);
            if (Filing::where('firm_id', $firm->id)->where('form', 'ddv04')->where('period', $period)->where('status', 'posted')->lockForUpdate()->exists()) {
                throw new DocumentLocked("Пријавата за {$period} е веќе означена како поднесена.");
            }
            if ($do > date('Y-m-d')) {
                throw ValidationException::withMessages(['period' => 'Периодот уште не е завршен.']);
            }
            $year = (int) substr($period, 0, 4);
            $o = Obrasci::presmetaj($firm, 'ddv04', $year, $period, false);
            $p = array_column($o['fields'], 'value', 'field');
            $f = Filing::create(['firm_id' => $firm->id, 'form' => 'ddv04', 'year' => $year, 'period' => $period, 'data' => $o, 'note' => $note, 'created_by' => $user->id,
                'app_version' => config('version.number'), 'version' => 1 + (int) Filing::where('firm_id', $firm->id)->where('form', 'ddv04')->where('year', $year)->where('period', $period)->max('version')]);
            $lines = self::stavki($firm, $period, $p);
            if ($lines !== []) {
                $f->update(['journal_entry_id' => Knizi::nalog($firm, $user, 'ДД', $do, "ДДВ-04 за {$period}", $lines, [], 'filing', $f->id)->id]);
            }

            return $f;
        }, 3);
    }
}
