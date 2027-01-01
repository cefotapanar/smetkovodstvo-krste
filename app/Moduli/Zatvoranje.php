<?php

namespace App\Moduli;

use App\Actions\Reports\Integrity;
use App\Exceptions\DocumentLocked;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\CashDesk;
use App\Models\CashVoucher;
use App\Models\ClosingStep;
use App\Models\DepreciationRun;
use App\Models\Document;
use App\Models\Filing;
use App\Models\Firm;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\OpenItemMatch;
use App\Models\Payroll;
use App\Models\PeriodLock;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Затворање на месец (проверки) и на година (налози): данок на добивка,
 * затворање на класите 4 и 7, резултат на 951/961, почетна состојба на
 * следната година. Секој чекор е обичен налог — се враќа со сторно.
 */
final class Zatvoranje
{
    // ── Месец ───────────────────────────────────────────────────────────────

    /** @return list<array{step: string, label: string, ok: bool|null, note: string}> ok = null: го потврдува човекот */
    public static function mesec(Firm $firm, int $year, int $month): array
    {
        $od = sprintf('%d-%02d-01', $year, $month);
        $do = date('Y-m-t', strtotime($od));
        $f = fn ($q) => $q->where('firm_id', $firm->id);
        $n = [];
        $dodaj = function (string $k, string $l, ?bool $ok, string $note = '') use (&$n) {
            $n[] = ['step' => $k, 'label' => $l, 'ok' => $ok, 'note' => $note];
        };

        $x = $f(JournalEntry::query())->where('status', JournalEntry::DRAFT)->whereBetween('date', [$od, $do])->count();
        $dodaj('drafts', 'Нема нацрт-налози', $x === 0, $x ? "$x непрокнижени" : '');
        $x = $f(Document::query())->whereIn('status', ['new', 'checked'])->whereBetween('date', [$od, $do])->count();
        $dodaj('documents', 'Сите документи се прокнижени', $x === 0, $x ? "$x непрокнижени" : '');

        $x = $f(BankStatement::query())->where('status', 'new')->whereBetween('date', [$od, $do])->count();
        $dodaj('statements', 'Сите изводи се прокнижени', $x === 0, $x ? "$x непрокнижени" : '');
        foreach ($f(BankAccount::query())->where('is_active', true)->get() as $b) {
            $s = BankStatement::where('bank_account_id', $b->id)->where('date', '<=', $do)->orderByDesc('date')->orderByDesc('id')->first();
            if ($s) {
                $k = self::saldoNaDen($firm, $b->account_id, $do, $b->currency);
                $i = Money::cents($s->closing);
                $dodaj('bank_'.$b->id, "Салдото на {$b->name} е како на изводот", $k === $i, $k === $i ? '' : 'Книги '.self::fmt($k).', извод '.self::fmt($i).($b->currency === 'MKD' ? '' : ' '.$b->currency));
            }
        }

        if ($month === 12 && $do <= now()->toDateString()) {
            try {
                $r = Naplata::kursniRazliki($firm, $do);
                $dodaj('fx', 'Девизните салда се по среден курс на 31.12', $r === [], $r ? 'Разлика '.self::fmt(array_sum(array_column($r, 'diff'))).' — „Курсна листа“ → „± Курсни разлики“' : '');
            } catch (ValidationException $e) {
                $dodaj('fx', 'Девизните салда се по среден курс на 31.12', false, $e->validator->errors()->first());
            }
        }

        $x = $f(CashVoucher::query())->where('status', 'new')->whereBetween('date', [$od, $do])->count();
        $dodaj('cash', 'Благајната е прокнижена', $x === 0, $x ? "$x непрокнижени" : '');
        foreach ($f(CashDesk::query())->where('is_active', true)->get() as $d) {
            $s = Blagajna::sostojba($d, $do);
            if ($s < 0) {
                $dodaj('cash_'.$d->id, "{$d->name} не е во минус", false, self::fmt($s));
            }
        }

        if ($f(FixedAsset::query())->where('kind', 'asset')->where('status', 'active')->exists() && $month === 12) {
            $ok = $f(DepreciationRun::query())->where('status', 'posted')->where('date_to', '>=', $do)->exists();
            $dodaj('depreciation', 'Амортизацијата е пресметана и прокнижена', $ok);
        }
        if ($f(\App\Models\Employee::query())->where('hired_at', '<=', $do)->where(fn ($q) => $q->whereNull('left_at')->orWhere('left_at', '>=', $od))->exists()) {
            $dodaj('payroll', 'Платата е пресметана и прокнижена', $f(Payroll::query())->where('year', $year)->where('month', $month)->where('status', 'posted')->exists());
        }
        if ($firm->vat_period === 'month' || $month % 3 === 0) {
            $p = Ddv::periodZa($firm, $do);
            $dodaj('vat', "ДДВ-04 за {$p} е поднесена", $f(Filing::query())->where('form', 'ddv04')->where('period', $p)->where('status', 'posted')->exists());
        }
        $dodaj('review', 'Прегледани се отворените ставки и картичките', null);
        $dodaj('sent', 'Месечниот извештај е пратен до управителот', null);

        $rac = ClosingStep::where('firm_id', $firm->id)->where('year', $year)->where('month', $month)->with('user')->get()->keyBy('step');

        return array_map(function ($s) use ($rac) {
            if ($s['ok'] === null && isset($rac[$s['step']]) && $rac[$s['step']]->done) {
                return ['ok' => true, 'manual' => true, 'note' => $rac[$s['step']]->user?->name.', '.$rac[$s['step']]->updated_at->format('d.m.Y')] + $s;
            }

            return $s + ['manual' => $s['ok'] === null];
        }, $n);
    }

    /** Девизно конто: салдото во валутата, не во денари. */
    private static function saldoNaDen(Firm $firm, int $konto, string $do, string $valuta = 'MKD'): int
    {
        $r = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->where('e.firm_id', $firm->id)
            ->where('e.status', 'posted')->where('e.year', (int) substr($do, 0, 4))->where('e.date', '<=', $do)->where('l.account_id', $konto)
            ->when($valuta !== 'MKD', fn ($q) => $q->where('l.currency', $valuta))
            ->selectRaw('SUM(l.debit) d, SUM(l.credit) c, SUM(l.fc_amount) fc')->first();
        if ($valuta !== 'MKD') {
            return Money::cents($r->fc ?? 0);
        }

        return Money::cents($r->d ?? 0) - Money::cents($r->c ?? 0);
    }

    private static function fmt(int $c): string
    {
        return number_format($c / 100, 2, ',', '.');
    }

    // ── Година ──────────────────────────────────────────────────────────────

    public const CEKORI = [
        'closing_tax' => 'Данок на добивка',
        'closing'     => 'Затворање на приходи и расходи, резултат',
        'opening'     => 'Почетна состојба за следната година',
        'transfer'    => 'Пренос на резултатот на претходни години',
    ];

    public static function nalog(Firm $firm, string $cekor, int $year): ?JournalEntry
    {
        return JournalEntry::where('firm_id', $firm->id)->where('source_type', $cekor)->where('source_id', $year)->where('status', JournalEntry::POSTED)
            ->whereNull('storno_of_id')->whereNotIn('id', JournalEntry::where('firm_id', $firm->id)->whereNotNull('storno_of_id')->select('storno_of_id'))
            ->with('type')->latest('id')->first();
    }

    public static function godina(Firm $firm, int $year): array
    {
        $cek = [];
        foreach (self::CEKORI as $k => $l) {
            $e = self::nalog($firm, $k, $year);
            $cek[] = ['step' => $k, 'label' => $l, 'done' => $e !== null, 'entry' => $e ? ['id' => $e->id, 'label' => $e->label()] : null];
        }
        $zakluceni = PeriodLock::where('firm_id', $firm->id)->where('year', $year)->count();
        $int = app(Integrity::class)->run($firm);

        return ['year' => $year, 'steps' => $cek, 'checks' => [
            ['label' => 'Нема нацрт-налози во годината', 'ok' => ! JournalEntry::where('firm_id', $firm->id)->where('year', $year)->where('status', JournalEntry::DRAFT)->exists(), 'note' => ''],
            ['label' => 'Синџирот на налози е цел', 'ok' => $int['chain_ok'] && $int['gaps'] === [], 'note' => $int['chain_ok'] ? '' : 'Прекинат кај '.$int['broken_at']['label']],
            ['label' => 'Заклучени месеци', 'ok' => $zakluceni === 12, 'note' => "$zakluceni од 12"],
            ['label' => 'Амортизација до 31.12.', 'ok' => ! FixedAsset::where('firm_id', $firm->id)->where('kind', 'asset')->where('status', 'active')->exists()
                || DepreciationRun::where('firm_id', $firm->id)->where('status', 'posted')->where('date_to', "$year-12-31")->exists(), 'note' => ''],
        ]];
    }

    /** @return list<array<string, mixed>> */
    public static function stavki(Firm $firm, string $cekor, int $year): array
    {
        return match ($cekor) {
            'closing_tax' => self::danok($firm, $year),
            'closing'     => self::zatvori($firm, $year),
            'opening'     => self::pocetna($firm, $year),
            'transfer'    => self::prenos($firm, $year),
            default       => throw ValidationException::withMessages(['step' => 'Непознат чекор.']),
        };
    }

    public static function izvrsi(Firm $firm, User $user, string $cekor, int $year): JournalEntry
    {
        return DB::transaction(function () use ($firm, $user, $cekor, $year) {
            \App\Actions\Ledger\Counters::lock($firm, 'chain');
            if ($e = self::nalog($firm, $cekor, $year)) {
                throw new DocumentLocked('Чекорот е веќе направен — '.$e->label().'. За повторување прво сторнирај го налогот.');
            }
            if ($cekor !== 'closing_tax' && JournalEntry::where('firm_id', $firm->id)->where('year', $year)->where('status', JournalEntry::DRAFT)->exists()) {
                throw ValidationException::withMessages(['step' => "Има нацрт-налози во {$year} — прокнижи ги или избриши ги."]);
            }
            if (in_array($cekor, ['opening', 'transfer'], true) && Obrasci::rezultat($firm, $year) !== 0) {
                throw ValidationException::withMessages(['step' => 'Прво затвори ги приходите и расходите.']);
            }
            $lines = self::stavki($firm, $cekor, $year);
            if ($lines === []) {
                throw ValidationException::withMessages(['step' => 'Нема што да се книжи за овој чекор.']);
            }
            [$vid, $datum] = match ($cekor) {
                'opening'  => ['ПС', ($year + 1).'-01-01'],
                'transfer' => ['ЗТ', ($year + 1).'-01-01'],
                default    => ['ЗТ', "$year-12-31"],
            };
            $e = Knizi::nalog($firm, $user, $vid, $datum, self::CEKORI[$cekor].' '.($cekor === 'opening' ? $year + 1 : $year), $lines, [], $cekor, $year);
            if ($cekor === 'opening') {
                self::prefrliZatvoranja($e, $lines, $year);
            }

            return $e;
        }, 3);
    }

    private static function red(int $konto, int $c, string $opis, array $jos = []): array
    {
        return $jos + ['account_id' => $konto, 'partner_id' => null, 'cost_center_id' => null, 'debit' => Money::db(max($c, 0)), 'credit' => Money::db(max(-$c, 0)), 'description' => $opis];
    }

    private static function danok(Firm $firm, int $year): array
    {
        $db = array_column(Obrasci::presmetaj($firm, 'db', $year, '', false)['fields'], 'value', 'field');
        $d = (int) $db['56'] * 100;
        if ($d <= 0) {
            return [];
        }
        $k = fn (string $s) => Konta::id($firm, 'zatvoranje', $s);
        $opis = "Данок на добивка за {$year}";
        $lines = [self::red($k('danok'), $d, $opis), self::red($k('danok_obvrska'), -$d, $opis)];
        // Платените аконтации (133) се одбиваат од обврската.
        $ak = min($d, max(0, self::poSaldo($firm, $year, Konta::code($firm, 'zatvoranje', 'danok_akontacii'))));
        if ($ak > 0) {
            $lines[] = self::red($k('danok_obvrska'), $ak, 'Одбиени аконтации');
            $lines[] = self::red($k('danok_akontacii'), -$ak, 'Одбиени аконтации');
        }

        return $lines;
    }

    private static function poSaldo(Firm $firm, int $year, string $prefiks): int
    {
        return array_sum(array_filter(Obrasci::salda($firm, $year, false), fn ($k) => str_starts_with((string) $k, $prefiks), ARRAY_FILTER_USE_KEY));
    }

    private static function zatvori(Firm $firm, int $year): array
    {
        $salda = Obrasci::salda($firm, $year, false);
        $id = Account::where('firm_id', $firm->id)->pluck('id', 'code');
        $k = fn (string $s) => Konta::id($firm, 'zatvoranje', $s);
        $lines = [];
        $trosoci = $vk7 = $danok = 0;
        foreach ($salda as $code => $s) {
            $code = (string) $code;
            if ($code[0] === '4') {
                $trosoci += $s;
                $lines[] = self::red($id[$code], -$s, 'Затворање на трошоци');
            } elseif ($code[0] === '7' && ! str_starts_with($code, '79')) {
                $vk7 += $s;
                $lines[] = self::red($id[$code], -$s, 'Затворање на приходи и расходи');
            } elseif (str_starts_with($code, '81')) {
                $danok += $s;
                $lines[] = self::red($id[$code], -$s, 'Затворање на данок од добивка');
            }
        }
        if ($lines === []) {
            return [];
        }
        // Распоред на трошоците врз приходот (492), па меѓусебно затворање со класата 4.
        $lines[] = self::red($k('razlika'), $trosoci, 'Трошоци врз товар на приходот');
        $lines[] = self::red($k('raspored'), -$trosoci, 'Распоред на трошоци');
        $lines[] = self::red($k('raspored'), $trosoci, 'Затворање на распоредот');
        $lines[] = self::red($k('razlika'), $vk7, 'Разлика на приходи и расходи');

        $pred = -($trosoci + $vk7);                     // + добивка пред оданочување
        $neto = $pred - $danok;
        if ($pred !== 0) {
            $konto = $k($pred > 0 ? 'dobivka_pred' : 'zaguba_pred');
            $lines[] = self::red($k('razlika'), $pred, 'Резултат пред оданочување');
            $lines[] = self::red($konto, -$pred, 'Резултат пред оданочување');
            $lines[] = self::red($konto, $pred, 'Затворање на резултатот');
        }
        if ($neto !== 0) {
            $n = $k($neto > 0 ? 'neto_dobivka' : 'neto_zaguba');
            $lines[] = self::red($n, -$neto, 'Нето резултат');
            $lines[] = self::red($n, $neto, 'Пренос на нето резултатот');
            $lines[] = self::red($k($neto > 0 ? 'dobivka_tekovna' : 'zaguba_tekovna'), -$neto, "Резултат за {$year}");
        }

        return array_values(array_filter($lines, fn ($l) => $l['debit'] !== '0.00' || $l['credit'] !== '0.00'));
    }

    /** Салда по конто; клиентските конта по ОТВОРЕНА СТАВКА — за да може фактурата да се затвори следната година. */
    private static function pocetna(Firm $firm, int $year): array
    {
        // Со незатворени приходи и расходи билансните конта не салдираат сами.
        if (self::nalog($firm, 'closing', $year) === null && DB::table('journal_entries')->where('firm_id', $firm->id)->where('year', $year)->where('status', 'posted')->exists()) {
            throw ValidationException::withMessages(['step' => 'Прво затвори ги приходите и расходите (чекор 2).']);
        }
        $opis = 'Почетна состојба '.($year + 1);
        $rows = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.firm_id', $firm->id)->where('e.status', 'posted')->where('e.year', $year)
            ->orderBy('a.code')->orderBy('e.date')->orderBy('l.id')
            ->get(['l.id', 'l.account_id', 'l.partner_id', 'l.cost_center_id', 'l.doc_number', 'l.doc_date', 'l.due_date', 'l.debit', 'l.credit', 'l.currency', 'l.fc_amount', 'a.code', 'a.needs_partner']);
        // Само затворањата во рамки на годината; уплата од јануари не ја намалува состојбата на 31.12.
        $ids = $rows->pluck('id')->flip();
        $zat = [];
        foreach (OpenItemMatch::where('firm_id', $firm->id)->get(['line_a_id', 'line_b_id', 'amount']) as $m) {
            if (isset($ids[$m->line_a_id], $ids[$m->line_b_id])) {
                $c = Money::cents($m->amount);
                $zat[$m->line_a_id] = ($zat[$m->line_a_id] ?? 0) + $c;
                $zat[$m->line_b_id] = ($zat[$m->line_b_id] ?? 0) + $c;
            }
        }
        $lines = $zbir = [];
        foreach ($rows as $r) {
            if (in_array($r->code[0], ['4', '7', '8'], true)) {
                continue;
            }
            $s = Money::cents($r->debit) - Money::cents($r->credit);
            if ($r->needs_partner && $r->partner_id) {
                $ost = ($s <=> 0) * (abs($s) - ($zat[$r->id] ?? 0));
                if ($ost !== 0) {
                    $jos = ['partner_id' => $r->partner_id, 'doc_number' => $r->doc_number, 'doc_date' => $r->doc_date, 'due_date' => $r->due_date, '_od' => $r->id];
                    if ($r->currency) {
                        $jos += ['currency' => $r->currency, 'fc_amount' => Money::db((int) round(Money::cents($r->fc_amount) * $ost / $s))];
                    }
                    $lines[] = self::red($r->account_id, $ost, $opis, $jos);
                }

                continue;
            }
            $key = $r->account_id.'|'.$r->partner_id.'|'.$r->currency;
            $zbir[$key] ??= [0, 0];
            $zbir[$key][0] += $s;
            $zbir[$key][1] += Money::cents($r->fc_amount ?? 0);
        }
        foreach ($zbir as $key => [$s, $fc]) {
            [$konto, $partner, $valuta] = explode('|', $key);
            if ($s !== 0) {
                $lines[] = self::red((int) $konto, $s, $opis, ($partner === '' ? [] : ['partner_id' => (int) $partner]) + ($valuta === '' ? [] : ['currency' => $valuta, 'fc_amount' => Money::db($fc)]));
            }
        }

        return $lines;
    }

    /** Уплата од новата година врзана за стара фактура → врзана за нејзината ставка во почетната состојба. */
    private static function prefrliZatvoranja(JournalEntry $e, array $lines, int $year): void
    {
        $nova = [];
        foreach ($e->lines->values() as $i => $l) {
            if (isset($lines[$i]['_od'])) {
                $nova[$lines[$i]['_od']] = $l->id;
            }
        }
        if ($nova === []) {
            return;
        }
        $stari = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->where('e.firm_id', $e->firm_id)->where('e.year', '<=', $year)->pluck('l.id')->flip();
        foreach (OpenItemMatch::where('firm_id', $e->firm_id)->get() as $m) {
            $a = isset($stari[$m->line_a_id]);
            if ($a === isset($stari[$m->line_b_id])) {
                continue;
            }
            $kol = $a ? 'line_a_id' : 'line_b_id';
            if (isset($nova[$m->{$kol}])) {
                $m->update([$kol => $nova[$m->{$kol}]]);
            }
        }
    }

    private static function prenos(Firm $firm, int $year): array
    {
        if (! self::nalog($firm, 'opening', $year)) {
            throw ValidationException::withMessages(['step' => 'Прво направи ја почетната состојба.']);
        }
        $k = fn (string $s) => Konta::id($firm, 'zatvoranje', $s);
        $lines = [];
        foreach ([['dobivka_tekovna', 'dobivka_prenos'], ['zaguba_tekovna', 'zaguba_prenos']] as [$od, $na]) {
            $s = self::poSaldo($firm, $year + 1, Konta::code($firm, 'zatvoranje', $od));
            if ($s !== 0) {
                $lines[] = self::red($k($od), -$s, "Резултат од {$year}");
                $lines[] = self::red($k($na), $s, "Резултат од {$year}");
            }
        }

        return $lines;
    }
}
