<?php

namespace App\Moduli;

use App\Exceptions\DocumentLocked;
use App\Models\Employee;
use App\Models\Firm;
use App\Models\JournalEntry;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Плата од бруто. Стапките се по датум (`parameters`) и се запишуваат со
 * пресметката — стара плата отворена подоцна се гледа со СВОИТЕ стапки.
 * Секој износ е цел денар, како во МПИН; нето е бруто минус заокружените
 * придонеси и данок.
 */
final class Plati
{
    public const PRIDONESI = ['pio' => 'plata.pio', 'health' => 'plata.zdravstvo', 'health_extra' => 'plata.dop_zdravstvo', 'unemployment' => 'plata.vrabotuvanje'];

    public const VNES = ['hours_work', 'hours_vacation', 'hours_sick', 'sick_percent', 'hours_overtime', 'hours_unpaid', 'bonus', 'deductions', 'deduction_note'];

    /** Работни часови во месецот (понеделник–петок × 8) — празниците што паѓаат во работен ден се платени и влегуваат. */
    public static function fond(int $year, int $month): int
    {
        $d = 0;
        for ($i = 1, $n = cal_days_in_month(CAL_GREGORIAN, $month, $year); $i <= $n; $i++) {
            $d += date('N', mktime(0, 0, 0, $month, $i, $year)) <= 5 ? 1 : 0;
        }

        return $d * 8;
    }

    /** @return array<string, float> */
    public static function stapki(Firm $firm, int $year, int $month): array
    {
        $den = sprintf('%d-%02d-01', $year, $month);
        $out = [];
        foreach (['pio', 'zdravstvo', 'dop_zdravstvo', 'vrabotuvanje', 'danok', 'osloboduvanje', 'najniska_osnovica', 'najvisoka_osnovica', 'minimalna_bruto', 'minat_trud', 'prekuvremeno'] as $k) {
            $out["plata.$k"] = Params::num("plata.$k", $den, $firm);
        }

        return $out;
    }

    /**
     * Чиста пресметка на една плата — без база, за да се проверува сама.
     *
     * @param  array<string, float>  $p
     * @return array<string, int> цели денари
     */
    public static function presmetaj(array $e, array $i, array $p, int $fond): array
    {
        $r = fn ($x) => (int) round($x);
        $udel = $e['weekly_hours'] / 40;
        $cas = $fond > 0 ? $e['gross'] / $fond : 0;           // цена на час од полното бруто
        $plateni = $i['hours_work'] + $i['hours_vacation'] + $i['hours_sick'];
        $osnovna = $cas * ($i['hours_work'] + $i['hours_vacation'] + $i['hours_sick'] * $i['sick_percent'] / 100);
        $minat = $osnovna * $e['years'] * $p['plata.minat_trud'] / 100;
        $prek = $cas * $i['hours_overtime'] * (1 + $p['plata.prekuvremeno'] / 100);
        $bruto = $r($osnovna + $minat + $prek + $i['bonus']);

        $osnovica = min($bruto, $r($p['plata.najvisoka_osnovica']));
        $o = ['gross' => $bruto, 'base' => $osnovica];
        $vk = 0;
        foreach (self::PRIDONESI as $k => $par) {
            $vk += $o[$k] = $r($osnovica * $p[$par] / 100);
        }

        // Под најниската основица (сразмерно на платените часови) разликата е на товар на фирмата.
        $najniska = $fond > 0 ? $r($p['plata.najniska_osnovica'] * min($plateni / $fond, $udel)) : 0;
        $o['top_up'] = 0;
        if ($bruto > 0 && $osnovica < $najniska) {
            foreach (self::PRIDONESI as $k => $par) {
                $o['top_up'] += $r($najniska * $p[$par] / 100) - $o[$k];
            }
            $o['base'] = $najniska;
        }

        $o['allowance'] = $e['allowance'] ? min($r($p['plata.osloboduvanje']), max(0, $bruto - $vk)) : 0;
        $o['tax_base'] = max(0, $bruto - $vk - $o['allowance']);
        $o['tax'] = $r($o['tax_base'] * $p['plata.danok'] / 100);
        $o['net'] = $bruto - $vk - $o['tax'];
        $o['payable'] = $o['net'] - $r($i['deductions']);

        return $o;
    }

    /** Полни години стаж на крајот на месецот. */
    public static function staz(Employee $e, int $year, int $month): int
    {
        if (! $e->seniority) {
            return 0;
        }
        $od = \Carbon\CarbonImmutable::parse($e->hired_at);
        $do = \Carbon\CarbonImmutable::create($year, $month)->endOfMonth();

        return intdiv((int) $od->diffInMonths($do) + (int) $e->prior_months, 12);
    }

    /** Нова или повторно пресметана плата за месецот. `$rows` = внес по вработен (часови, додатоци). */
    public static function save(Firm $firm, User $user, array $data, ?Payroll $p = null): Payroll
    {
        if ($p && $p->status !== 'new') {
            throw new DocumentLocked('Платата е прокнижена — прво сторнирај го налогот.');
        }

        return DB::transaction(function () use ($firm, $user, $data, $p) {
            $year = (int) ($data['year'] ?? $p->year);
            $month = (int) ($data['month'] ?? $p->month);
            if (Payroll::where('firm_id', $firm->id)->where('year', $year)->where('month', $month)->when($p, fn ($q) => $q->where('id', '!=', $p->id))->exists()) {
                throw ValidationException::withMessages(['month' => sprintf('Плата за %02d/%d веќе постои.', $month, $year)]);
            }
            $p ??= new Payroll(['firm_id' => $firm->id, 'created_by' => $user->id]);
            $params = self::stapki($firm, $year, $month);
            $kraj = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));
            $p->fill(['year' => $year, 'month' => $month, 'date' => $data['date'] ?? $kraj, 'pay_date' => $data['pay_date'] ?? null, 'hours' => $data['hours'] ?? $p->hours ?? self::fond($year, $month), 'params' => $params])->save();

            $stari = $p->rows()->get()->keyBy('employee_id');
            $vnes = collect($data['rows'] ?? [])->keyBy('employee_id');
            $vrab = Employee::where('firm_id', $firm->id)->where('hired_at', '<=', $kraj)
                ->where(fn ($q) => $q->whereNull('left_at')->orWhere('left_at', '>=', "$year-".sprintf('%02d', $month).'-01'))->orderBy('name')->get();
            if ($vrab->isEmpty()) {
                throw ValidationException::withMessages(['rows' => 'Нема вработени за овој месец.']);
            }

            $z = ['gross' => 0, 'contributions' => 0, 'tax' => 0, 'net' => 0];
            PayrollItem::where('payroll_id', $p->id)->whereNotIn('employee_id', $vrab->pluck('id'))->delete();
            foreach ($vrab as $e) {
                $zad = ['hours_work' => self::casovi($e, $year, $month, $p->hours), 'hours_vacation' => 0, 'hours_sick' => 0, 'sick_percent' => 70, 'hours_overtime' => 0,
                    'hours_unpaid' => 0, 'bonus' => 0, 'deductions' => 0, 'deduction_note' => null];
                $i = array_intersect_key(array_filter((array) ($vnes[$e->id] ?? []), fn ($x) => $x !== null), $zad)
                    + ($stari->has($e->id) ? $stari[$e->id]->only(array_keys($zad)) : []) + $zad;
                $i = array_map(fn ($x) => is_numeric($x) ? (float) $x : $x, $i);
                $o = self::presmetaj(['gross' => (float) $e->gross, 'weekly_hours' => (float) $e->weekly_hours, 'allowance' => $e->allowance, 'years' => self::staz($e, $year, $month)], $i, $params, (int) $p->hours);
                if ($o['payable'] < 0) {
                    throw ValidationException::withMessages(['rows' => "{$e->name}: одбивките се поголеми од нето платата."]);
                }
                PayrollItem::updateOrCreate(['payroll_id' => $p->id, 'employee_id' => $e->id], $i + $o);
                $z['gross'] += $o['gross'];
                $z['contributions'] += $o['pio'] + $o['health'] + $o['health_extra'] + $o['unemployment'] + $o['top_up'];
                $z['tax'] += $o['tax'];
                $z['net'] += $o['net'];
            }
            $p->update($z);

            return $p->unsetRelation('rows');
        });
    }

    /** Часови за вработен што почнал или заминал среде месец. */
    private static function casovi(Employee $e, int $year, int $month, int $fond): float
    {
        $od = max(substr($e->hired_at, 0, 10), sprintf('%d-%02d-01', $year, $month));
        $kraj = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));
        $do = $e->left_at ? min(substr($e->left_at, 0, 10), $kraj) : $kraj;
        $d = 0;
        for ($t = strtotime($od); $t <= strtotime($do); $t = strtotime('+1 day', $t)) {
            $d += date('N', $t) <= 5 ? 1 : 0;
        }

        return round(min($d * 8, $fond) * (float) $e->weekly_hours / 40, 2);
    }

    public static function stavki(Payroll $p): array
    {
        $firm = Firm::findOrFail($p->firm_id);
        $opis = sprintf('Плата %02d/%d', $p->month, $p->year);
        $d = [];
        $k = array_fill_keys(['neto', 'pio', 'zdravstvo', 'dop_zdravstvo', 'vrabotuvanje', 'danok', 'zabrani'], 0);
        foreach ($p->rows()->with('employee')->get() as $i) {
            $key = ($i->employee->production ? 'bruto_proizvodstvo' : 'bruto').'|'.$i->employee->cost_center_id;
            $c = fn ($x) => Money::cents($i->{$x});
            $d[$key] = ($d[$key] ?? 0) + $c('gross') + $c('top_up');
            $k['neto'] += $c('payable');
            $k['zabrani'] += $c('deductions');
            $k['danok'] += $c('tax');
            // Доплатата до најниска основица се дели по истите стапки.
            $vk = array_sum(array_map(fn ($x) => (float) $p->params[$x], self::PRIDONESI));
            $ost = $c('top_up');
            foreach (['health' => 'zdravstvo', 'health_extra' => 'dop_zdravstvo', 'unemployment' => 'vrabotuvanje', 'pio' => 'pio'] as $pole => $slot) {
                $dop = $pole === 'pio' ? $ost : (int) round($c('top_up') * (float) $p->params[self::PRIDONESI[$pole]] / $vk / 100) * 100;
                $ost -= $pole === 'pio' ? 0 : $dop;
                $k[$slot] += $c($pole) + $dop;
            }
        }
        $lines = [];
        foreach ($d as $key => $c) {
            [$slot, $cc] = explode('|', $key);
            $lines[] = ['account_id' => Konta::id($firm, 'plata', $slot), 'partner_id' => null, 'cost_center_id' => $cc === '' ? null : (int) $cc, 'debit' => Money::db($c), 'credit' => '0', 'description' => $opis];
        }
        foreach ($k as $slot => $c) {
            if ($c !== 0) {
                $lines[] = ['account_id' => Konta::id($firm, 'plata', $slot), 'partner_id' => null, 'debit' => '0', 'credit' => Money::db($c), 'description' => $opis.' — '.Konta::DEFAULTS['plata'][$slot][1]];
            }
        }

        return $lines;
    }

    public static function knizi(Payroll $p, User $user): JournalEntry
    {
        return DB::transaction(function () use ($p, $user) {
            \App\Actions\Ledger\Counters::lock(Firm::findOrFail($p->firm_id), 'chain');
            $p = Payroll::whereKey($p->id)->lockForUpdate()->firstOrFail();
            if ($p->status !== 'new') {
                throw new DocumentLocked('Платата е веќе прокнижена.');
            }
            $e = Knizi::nalog(Firm::findOrFail($p->firm_id), $user, 'ПЛ', substr($p->date, 0, 10), sprintf('Плата за %02d/%d', $p->month, $p->year), self::stavki($p), [], 'payroll', $p->id);
            $p->update(['status' => 'posted', 'journal_entry_id' => $e->id]);

            return $e;
        }, 3);
    }

    /**
     * МПИН датотека. ⚠ Имињата на полињата се од упатството на УЈП; коренот
     * и шифрите што УЈП не ги објавува (општина, вид вработување) се ставаат
     * од „МПИН шифри“ на вработениот — пред прво праќање се споредува со
     * датотека од сегашната програма за плати.
     */
    public static function mpin(Payroll $p, Firm $firm): string
    {
        $x = new \XMLWriter;
        $x->openMemory();
        $x->setIndent(true);
        $x->startDocument('1.0', 'UTF-8');
        $x->startElement('MPIN');
        $rows = $p->rows()->with('employee')->get();
        $s = fn (string $k) => (string) (int) $rows->sum(fn ($i) => (float) $i->{$k});
        $x->startElement('Zaglavie');
        foreach (['EdbIsplatitel' => preg_replace('/\D/', '', (string) $firm->tax_id), 'SifraVidObvrznik' => '', 'SifraVidObvrska' => '', 'MesecPridonesi' => sprintf('%02d', $p->month),
            'GodinaPridonesi' => (string) $p->year, 'BrojVraboteni' => (string) $rows->count(), 'BrutoIznosVk' => $s('gross'), 'ZadPIOIznosVk' => $s('pio'), 'ZadFZOIznosVk' => $s('health'),
            'ZadPovredaRabIznosVk' => $s('health_extra'), 'ZadVrabotuvanjeIznosVk' => $s('unemployment'), 'PersonalenDanokIznosVk' => $s('tax'), 'NetoIznosVk' => $s('net'),
            'EfektivnoNetoIznosVk' => $s('payable'), 'DanocnoOslobIznosVk' => $s('allowance')] as $k => $v) {
            $x->writeElement($k, $v);
        }
        $x->endElement();
        foreach ($rows->values() as $n => $i) {
            $e = $i->employee;
            $sifri = [];
            parse_str(str_replace([';', ' '], ['&', ''], (string) $e->mpin_codes), $sifri);
            $x->startElement('Stavka');
            $cas = (float) $i->hours_work + (float) $i->hours_vacation + (float) $i->hours_sick;
            foreach (['RedenBroj' => $n + 1, 'VrabotenEmbg' => $e->embg, 'SifraOpstina' => (string) $e->municipality, 'TransakciskaSmetka' => (string) $e->bank_account,
                'BrutoIznosVkVrab' => (int) $i->gross, 'ZadPIOIznosVkVrab' => (int) $i->pio, 'ZadFZOIznosVkVrab' => (int) $i->health, 'ZadPovredaRabIznosVkVrab' => (int) $i->health_extra,
                'ZadVrabotuvanjeIznosVkVrab' => (int) $i->unemployment, 'PersonalenDanokIznosVkVrab' => (int) $i->tax, 'NetoIznosVkVrab' => (int) $i->net, 'EfektivnoNetoIznosVkVrab' => (int) $i->payable,
                'DanocnoOslobIznosVkVrab' => (int) $i->allowance, 'RabotniCasoviVkVrab' => $cas] as $k => $v) {
                $x->writeElement($k, (string) $v);
            }
            $x->startElement('Detal');
            foreach (['RedenBroj' => 1, 'SifraRabotenOdnos' => $sifri['odnos'] ?? '', 'BrojDogovor' => (string) $e->contract_no, 'DatumPocetok' => substr($e->hired_at, 0, 10),
                'DatumZavrsuvanje' => $e->left_at ? substr($e->left_at, 0, 10) : '', 'SifraTipRabotenCas' => $sifri['cas'] ?? '', 'BrojCasovi' => $cas, 'BrutoIznos' => (int) $i->gross] as $k => $v) {
                $x->writeElement($k, (string) $v);
            }
            $x->endElement();
            $x->endElement();
        }
        $x->endElement();

        return $x->outputMemory();
    }
}
