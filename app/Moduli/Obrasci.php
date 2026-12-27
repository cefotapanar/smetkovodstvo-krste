<?php

namespace App\Moduli;

use App\Models\Firm;
use App\Models\Payroll;
use App\Models\StatementValue;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Пополнува образец (БС, БУ, ДЕ, ДБ, ДБ-ВП, ДДВ-04) од прокнижените налози.
 * Описот на полињата е податок — `database/data/obrasci.php`.
 *
 * Човекот може да внесе своја вредност во секое поле (`statement_values`) —
 * таа важи пред пресметаната и се гледа означена, за да не се мисли дека
 * дошла од книгите. Износите во обрасците се цели денари.
 */
final class Obrasci
{
    public const RACNI = 'manual';

    private static ?array $def = null;

    public static function def(string $form): array
    {
        self::$def ??= require database_path('data/obrasci.php');

        return self::$def[$form] ?? throw new \InvalidArgumentException("Непознат образец {$form}");
    }

    /**
     * @return array{form: string, title: string, year: int, fields: list<array<string, mixed>>, checks: list<array{label: string, ok: bool, note: string}>}
     */
    public static function presmetaj(Firm $firm, string $form, int $year, string $period = '', bool $soLani = true): array
    {
        $def = self::def($form);
        $racni = self::racni($firm, $form, $year, $period);
        [$v, $avto, $checks] = self::vrednosti($firm, $form, $year, $period, $racni->map(fn ($r) => $r->value)->all());

        $lani = [];
        if ($soLani && in_array($form, ['bs', 'bu'], true)) {
            $rl = self::racni($firm, $form, $year - 1, '')->map(fn ($r) => $r->value)->all();
            [$lani] = self::vrednosti($firm, $form, $year - 1, '', $rl);
        }

        return ['form' => $form, 'title' => $def['title'], 'year' => $year, 'period' => $period, 'fields' => array_map(fn ($f) => [
            'field' => $f[0], 'label' => $f[1], 'value' => $v[$f[0]] ?? 0, 'auto' => $avto[$f[0]] ?? null, 'previous' => $lani === [] ? null : ($lani[$f[0]] ?? 0),
            'source' => isset($racni[$f[0]]) ? self::RACNI : ($f[2] === null ? 'empty' : (preg_match('/^[fm]:/', $f[2]) ? 'sum' : 'books')),
            'rule' => $f[2], 'note' => $racni[$f[0]]->note ?? null,
        ], $def['fields']), 'checks' => $checks];
    }

    private static function racni(Firm $firm, string $form, int $year, string $period)
    {
        return StatementValue::where('firm_id', $firm->id)->where('form', $form)->where('year', $year)->where('period', $period)->whereNotNull('value')->get()->keyBy('field');
    }

    /** @return array{0: array<string, float|int>, 1: array<string, float|int>, 2: list<array<string, mixed>>} */
    private static function vrednosti(Firm $firm, string $form, int $year, string $period, array $racni): array
    {
        $def = self::def($form)['fields'];
        $v = $checks = [];
        $formuli = [];

        if (in_array($form, ['bs', 'bu', 'de'], true)) {
            $salda = self::salda($firm, $year, $form !== 'bs');
            [$v, $nerasporedeni] = $form === 'de' ? [self::direktno($def, $salda), []] : self::rasporedi($def, $salda, $form);
            if ($form !== 'de') {
                $checks[] = ['label' => 'Сите конта со салдо се во некое поле', 'ok' => $nerasporedeni === [],
                    'note' => $nerasporedeni === [] ? '' : 'Нераспоредени: '.implode(', ', $nerasporedeni)];
            }
        }
        if ($form === 'bs') {
            $rez = self::rezultat($firm, $year);
            $v['077'] = Money::cents($v['077'] ?? 0) / 100 + max($rez, 0) / 100;
            $v['078'] = Money::cents($v['078'] ?? 0) / 100 + max(-$rez, 0) / 100;
        }
        if ($form === 'bu') {
            [$danok, $prid] = self::davackiPlata($firm, $year);
            $v['215'] = $danok / 100;
            $v['216'] = $prid / 100;
            $v['214'] = ($v['214'] ?? 0) - ($danok + $prid) / 100;
        }

        foreach ($def as [$f, , $r]) {
            if ($r !== null && preg_match('/^([fm]):(.+)$/', $r, $m)) {
                $formuli[$f] = [$m[1], $m[2]];
            } elseif ($r !== null && preg_match('/^([zvxt]):(.+)$/', $r, $m)) {
                $v[$f] = match ($m[1]) {
                    'z' => self::proizvodi($firm, $year, $m[2]) / 100,
                    'v' => $m[2] === 'meseci' ? 12 : self::vraboteni($firm, $year),
                    't' => (Ddv::polinja($firm, $period)[$m[2]] ?? 0) / 100,
                    'x' => null,
                };
            }
        }
        if (in_array($form, ['db', 'dbvp'], true)) {
            $v = Dobivka::polinja($firm, $form, $year) + $v;
        }

        // Цели денари пред собирањето: збирот на образецот мора да е збир на прикажаните броеви.
        $v = array_map(fn ($x) => is_int($x) ? $x : (int) round((float) $x), array_filter($v, fn ($x) => $x !== null));
        $avto = $v;
        $v = array_map(fn ($x) => 0 + $x, $racni) + $v;

        // Формулите зависат една од друга — се минува додека сè не се смири.
        for ($i = 0; $i < 12; $i++) {
            $pred = $v;
            foreach ($formuli as $f => [$tip, $izraz]) {
                $x = self::izraz($izraz, $v);
                $avto[$f] = $tip === 'm' ? max(0, $x) : $x;
                if (! isset($racni[$f])) {
                    $v[$f] = $avto[$f];
                }
            }
            if ($form === 'db') {
                $avto['50'] = (int) round($v['49'] * Params::num('dobivka.danok', "$year-12-31") / 100);
                isset($racni['50']) || $v['50'] = $avto['50'];
            }
            if ($v === $pred) {
                break;
            }
        }

        if ($form === 'bs') {
            $r = ($v['063'] ?? 0) - ($v['111'] ?? 0);
            // Заокружувањето на секое поле во денари може да остави разлика од неколку денари.
            $checks[] = ['label' => 'Активата е еднаква на пасивата', 'ok' => $r === 0, 'note' => $r === 0 ? '' : "Разлика {$r} денари".(abs($r) <= 10 ? ' (од заокружување — дотерај рачно едно поле)' : '')];
        }
        if ($form === 'bu') {
            $k = (int) round(self::rezultat($firm, $year, true) / 100);
            $o = ($v['255'] ?? 0) - ($v['256'] ?? 0);
            $checks[] = ['label' => 'Резултатот е ист како во книгите', 'ok' => abs($k - $o) <= 10, 'note' => abs($k - $o) <= 10 ? '' : "Во книгите {$k}, во образецот {$o}"];
        }

        return [$v, $avto, $checks];
    }

    private static function izraz(string $izraz, array $v): int
    {
        preg_match_all('/([+-]?)(\d+)/', $izraz, $m, PREG_SET_ORDER);

        return array_sum(array_map(fn ($x) => ($x[1] === '-' ? -1 : 1) * (int) ($v[$x[2]] ?? 0), $m));
    }

    /**
     * Салдо (должи − побарува, стотинки) по шифра. Успехот е без завршните
     * налози на годината (`closing`) — тие ги нулираат класите 4 и 7.
     *
     * @return array<string, int>
     */
    public static function salda(Firm $firm, int $year, bool $bezZatvoranje, ?string $do = null): array
    {
        $rows = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.firm_id', $firm->id)->where('e.status', 'posted')->where('e.year', $year)
            ->when($bezZatvoranje, fn ($q) => $q->where(fn ($w) => $w->whereNull('e.source_type')->orWhere('e.source_type', '!=', 'closing')))
            ->when($do, fn ($q) => $q->where('e.date', '<=', $do))
            ->groupBy('a.code')->selectRaw('a.code, SUM(l.debit) d, SUM(l.credit) c')->get();
        $out = [];
        foreach ($rows as $r) {
            $s = Money::cents($r->d) - Money::cents($r->c);
            if ($s !== 0) {
                $out[(string) $r->code] = $s;
            }
        }

        return $out;
    }

    /** Секое конто во едно поле — по најдолгиот почеток. */
    private static function rasporedi(array $def, array $salda, string $form): array
    {
        $mapa = [];
        foreach ($def as [$f, , $r]) {
            if ($r !== null && preg_match('/^([DP]):(.+)$/', $r, $m)) {
                foreach (explode(',', $m[2]) as $p) {
                    $mapa[$p] = [$f, $m[1] === 'D' ? 1 : -1];
                }
            }
        }
        $v = $bez = [];
        foreach ($salda as $code => $s) {
            $code = (string) $code;
            $klasa = $code[0];
            if ($form === 'bs' ? in_array($klasa, ['4', '7', '8'], true) : ! in_array($klasa, ['4', '7', '8'], true)) {
                continue;
            }
            // Производи: трошокот по видови останува цел, а 490/491 и 700 се промена на залиха (АОП 204/205).
            if ($form === 'bu' && in_array(substr($code, 0, 3), ['490', '491', '492', '700', '790', '800', '801', '820', '821'], true)) {
                continue;
            }
            for ($p = $code; $p !== ''; $p = substr($p, 0, -1)) {
                if (isset($mapa[$p])) {
                    [$f, $z] = $mapa[$p];
                    $v[$f] = ($v[$f] ?? 0) + $z * $s;
                    break;
                }
            }
            if ($p === '') {
                $bez[] = $code;
            }
        }

        return [array_map(fn ($c) => $c / 100, $v), $bez];
    }

    /** ДЕ: полињата се преклопуваат, па секое поле си ги собира своите конта. */
    private static function direktno(array $def, array $salda): array
    {
        $v = [];
        foreach ($def as [$f, , $r]) {
            if ($r !== null && preg_match('/^([DP]):(.+)$/', $r, $m)) {
                $c = 0;
                foreach ($salda as $code => $s) {
                    foreach (explode(',', $m[2]) as $p) {
                        if (str_starts_with((string) $code, $p)) {
                            $c += ($m[1] === 'D' ? 1 : -1) * $s;
                            break;
                        }
                    }
                }
                $v[$f] = $c / 100;
            }
        }

        return $v;
    }

    /**
     * Резултат во стотинки (+ добивка) од класите 4, 7 и 8.
     * За БС — она што сè уште не е пренесено на 951/961; за проверка на БУ — без завршните налози.
     */
    public static function rezultat(Firm $firm, int $year, bool $bezZatvoranje = false): int
    {
        $c = 0;
        foreach (self::salda($firm, $year, $bezZatvoranje) as $code => $s) {
            if (in_array(((string) $code)[0], ['4', '7', '8'], true)) {
                $c -= $s;
            }
        }

        return $c;
    }

    /** @return array{0: int, 1: int} персонален данок и придонеси пресметани на плата (стотинки) */
    private static function davackiPlata(Firm $firm, int $year): array
    {
        $p = Payroll::where('firm_id', $firm->id)->where('year', $year)->where('status', 'posted')->selectRaw('SUM(tax) t, SUM(contributions) c')->first();

        return [Money::cents($p->t ?? 0), Money::cents($p->c ?? 0)];
    }

    /** Залиха на производи (60, 63) на почеток/крај. */
    private static function proizvodi(Firm $firm, int $year, string $koga): int
    {
        $rows = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')->join('journal_types as t', 't.id', '=', 'e.journal_type_id')
            ->where('e.firm_id', $firm->id)->where('e.status', 'posted')->where('e.year', $year)
            ->where(fn ($q) => $q->where('a.code', 'like', '60%')->orWhere('a.code', 'like', '63%'))
            ->when($koga === 'poc', fn ($q) => $q->where('t.is_opening', true))
            ->selectRaw('SUM(l.debit) d, SUM(l.credit) c')->first();

        return Money::cents($rows->d ?? 0) - Money::cents($rows->c ?? 0);
    }

    /** Просечен број вработени: платени часови ÷ фонд, просек по месеци. */
    private static function vraboteni(Firm $firm, int $year): int
    {
        $vk = 0.0;
        foreach (Payroll::where('firm_id', $firm->id)->where('year', $year)->with('rows')->get() as $p) {
            $casovi = $p->rows->sum(fn ($i) => (float) $i->hours_work + (float) $i->hours_vacation + (float) $i->hours_sick);
            $vk += $p->hours > 0 ? $casovi / $p->hours : 0;
        }

        return (int) round($vk / 12);
    }

    public static function vnesi(Firm $firm, int $userId, string $form, int $year, string $period, string $field, ?string $value, ?string $note): void
    {
        abort_unless(in_array($field, array_column(self::def($form)['fields'], 0), true), 422, 'Непознато поле.');
        StatementValue::updateOrCreate(['firm_id' => $firm->id, 'form' => $form, 'year' => $year, 'period' => $period, 'field' => $field],
            ['value' => $value === '' ? null : $value, 'note' => $note, 'updated_by' => $userId]);
    }
}
