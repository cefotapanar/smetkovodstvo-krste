<?php

namespace App\Izvestai;

use App\Actions\Reports\Card;
use App\Actions\Reports\Period;
use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\CashDesk;
use App\Models\CashVoucher;
use App\Models\ExchangeRate;
use App\Models\Firm;
use App\Models\PaymentOrder;
use App\Moduli\Naplata;
use App\Support\Money;

final class Pari
{
    public static function blagajna(Firm $f, array $p): Opis
    {
        $d = CashDesk::where('firm_id', $f->id)->findOrFail($p['cash_desk_id']);
        $c = app(Card::class)->account($f, $d->account, Period::fromInput($p['from'], $p['to']));
        $vlez = $izlez = 0;
        $r = [['_b' => 1, 'opis' => 'Почетна состојба', 'saldo' => $c['opening']['balance']]];
        foreach ($c['lines'] as $l) {
            $vlez += Money::cents($l['debit']);
            $izlez += Money::cents($l['credit']);
            $r[] = ['date' => $l['date'], 'nalog' => $l['label'], 'broj' => $l['doc_number'], 'opis' => $l['description'], 'vlez' => $l['debit'], 'izlez' => $l['credit'], 'saldo' => $l['balance']];
        }
        $o = (new Opis("Благајнички дневник — {$d->name}"))->del([['date', 'Датум', 'date'], ['broj', 'Број'], ['opis', 'Опис'], ['vlez', 'Уплата', 'money'], ['izlez', 'Исплата', 'money'], ['saldo', 'Состојба', 'money'], ['nalog', 'Налог']], $r,
            ['opis' => 'Вкупно', 'vlez' => Money::out($vlez), 'izlez' => Money::out($izlez), 'saldo' => $c['totals']['balance']])->potpisi('Благајник', 'Контролирал');
        if ($n = CashVoucher::where('cash_desk_id', $d->id)->where('status', 'new')->whereBetween('date', [$p['from'], $p['to']])->count()) {
            $o->zabeleska("⚠ Во периодот има {$n} непрокнижени налози — не се во дневникот.");
        }

        return $o;
    }

    public static function uplatnica(Firm $f, array $p): Opis
    {
        $v = CashVoucher::where('firm_id', $f->id)->with(['desk', 'partner', 'account'])->findOrFail($p['id']);
        $vl = $v->direction === 'in';

        return (new Opis(($vl ? 'Каса прими' : 'Каса исплати')." бр. {$v->number}/{$v->year}", date('d.m.Y', strtotime($v->date))." · {$v->desk->name}"))
            ->podatoci([($vl ? 'Од' : 'На') => trim(($v->partner?->name ?? '').' '.($v->person ?? '')), 'Износ (денари)' => (float) $v->amount, 'Основ' => $v->description, 'Документ' => $v->doc_number, 'Конто' => $v->account->code.' '.$v->account->name])
            ->potpisi('Благајник', $vl ? 'Уплатил' : 'Примил', 'Одобрил');
    }

    public static function izvod(Firm $f, array $p): Opis
    {
        $s = BankStatement::where('firm_id', $f->id)->with(self::ZA_IZVOD)->findOrFail($p['id']);

        return self::eden(new Opis("Извод {$s->number}/{$s->year}"), $s);
    }

    /** Повеќе изводи одеднаш (за архива), секој на своја страна. */
    public static function izvodi(Firm $f, array $p): Opis
    {
        $site = BankStatement::where('firm_id', $f->id)->with(self::ZA_IZVOD)->when($p['ids'] ?? null, fn ($q, $i) => $q->whereIn('id', explode(',', $i)), fn ($q) => $q->whereBetween('date', [$p['from'], $p['to']]))
            ->orderBy('bank_account_id')->orderBy('date')->orderBy('id')->get();
        $o = new Opis('Банкарски изводи');
        foreach ($site as $i => $s) {
            self::eden($o, $s, "Извод {$s->number}/{$s->year}", $i > 0);
        }

        return $site->isEmpty() ? $o->zabeleska('Нема изводи.') : $o;
    }

    private const ZA_IZVOD = ['bankAccount', 'rows.account', 'rows.partner'];

    /** Редовите како кај банката: уплата распределена на три фактури е пак еден ред, со сите конта. */
    private static function eden(Opis $o, BankStatement $s, ?string $naslov = null, bool $nova = false): Opis
    {
        $n = fn ($v) => number_format((float) $v, 2, ',', '.');
        $r = [];
        $pred = null;
        foreach ($s->rows as $x) {
            $k = $x->reference ? "{$x->reference}|{$x->cp_account}|{$x->cp_name}" : null;
            if ($k === null || $k !== $pred) {
                $r[] = ['br' => count($r) + 1, 'strana' => trim(($x->cp_name ?? $x->partner?->name ?? '').($x->cp_account ? " · {$x->cp_account}" : ''), ' ·'), 'opis' => $x->purpose, 'code' => $x->code, '_k' => [], 'i' => 0, 'o' => 0];
                $pred = $k;
            }
            $z = &$r[count($r) - 1];
            $z['_k'][] = $x->account?->code ?? '—';
            $x->netted || $z[$x->direction === 'in' ? 'i' : 'o'] += Money::cents($x->amount);
            unset($z);
        }
        $red = array_map(fn ($z) => ['konto' => implode(', ', array_unique($z['_k'])), 'in' => $z['i'] ? Money::out($z['i']) : null, 'out' => $z['o'] ? Money::out($z['o']) : null] + $z, $r);

        return $o->del([['br', 'Р.бр.', 'int'], ['strana', 'Уплаќач / примач'], ['opis', 'Цел на дознака'], ['code', 'Шифра'], ['konto', 'Конто'], ['in', 'Уплата', 'money'], ['out', 'Исплата', 'money']], $red,
            ['opis' => 'Вкупно', 'in' => Money::out(array_sum(array_column($r, 'i'))), 'out' => Money::out(array_sum(array_column($r, 'o')))], $naslov,
            ["{$s->bankAccount->name} · сметка {$s->bankAccount->number}".($s->bankAccount->currency === 'MKD' ? '' : " · {$s->bankAccount->currency}").' · датум '.date('d.m.Y', strtotime((string) $s->date)),
                "Претходна состојба: {$n($s->opening)} · Нова состојба: {$n($s->closing)}"], $nova);
    }

    public static function banki(Firm $f, array $p): Opis
    {
        $r = [];
        foreach (BankAccount::where('firm_id', $f->id)->with('account')->orderBy('name')->get() as $b) {
            $c = app(Card::class)->account($f, $b->account, Period::fromInput($p['from'], $p['to']));
            $r[] = ['name' => $b->name, 'number' => $b->number, 'konto' => $b->account->code, 'poc' => $c['opening']['balance'], 'in' => $c['totals']['debit'], 'out' => $c['totals']['credit'], 'saldo' => $c['totals']['balance']];
        }

        return (new Opis('Промет и салдо по банкарски сметки'))->del([['name', 'Сметка'], ['number', 'Број'], ['konto', 'Конто'], ['poc', 'Почетно', 'money'], ['in', 'Уплати', 'money'], ['out', 'Исплати', 'money'], ['saldo', 'Салдо', 'money']], $r);
    }

    /** ПП30/ПП50/ПП53 — податоците за секој налог; банките примаат внес преку е-банкарство. */
    public static function nalozi(Firm $f, array $p): Opis
    {
        $n = PaymentOrder::where('firm_id', $f->id)->with('bankAccount')->when($p['ids'] ?? null, fn ($q, $i) => $q->whereIn('id', explode(',', $i)), fn ($q) => $q->whereBetween('date', [$p['from'], $p['to']]))->orderBy('date')->orderBy('id')->get();
        $o = new Opis('Налози за плаќање');
        foreach ($n as $i => $x) {
            $o->podatoci(array_filter(['Налогодавач' => $f->name, 'Сметка на налогодавачот' => $x->bankAccount?->number, 'Примач' => trim("{$x->recipient}, {$x->recipient_place}", ', '), 'Сметка на примачот' => $x->recipient_account, 'Банка на примачот' => $x->recipient_bank,
                'Износ (денари)' => (float) $x->amount, 'Цел на дознаката' => $x->purpose, 'Шифра' => $x->code, 'Повикување на број (задолжување)' => $x->reference_debit, 'Повикување на број (одобрување)' => $x->reference_credit,
                'Уплатна сметка' => $x->budget_account, 'Приходна шифра и програма' => $x->budget_code, 'Даночен период' => $x->period, 'Датум на валута' => date('d.m.Y', strtotime($x->date))], fn ($v) => $v !== null && $v !== ''),
                substr_replace($x->form, ' ', 2, 0).' — '.$x->recipient, $i > 0 && $i % 3 === 0, [], []);
        }
        if ($n->isEmpty()) {
            $o->zabeleska('Нема налози.');
        }

        return $o->potpisi('Потпис на налогодавачот');
    }

    public static function kursna(Firm $f, array $p): Opis
    {
        $den = ExchangeRate::where('date', '<=', $p['date'])->max('date');

        return (new Opis('Курсна листа на НБРСМ (среден курс)', $den ? date('d.m.Y', strtotime($den)) : 'нема податоци'))->del([['currency', 'Валута'], ['rate', 'Денари за 1', 'rate']], ExchangeRate::where('date', $den)->orderBy('currency')->get()->map(fn ($r) => ['currency' => $r->currency, 'rate' => (float) $r->rate])->all());
    }

    public static function kursni(Firm $f, array $p): Opis
    {
        $x = Naplata::kursniRazliki($f, $p['date']);

        return (new Opis('Пресметка на курсни разлики'))->del([['code', 'Конто'], ['partner', 'Клиент'], ['currency', 'Валута'], ['fc', 'Девизно салдо', 'money'], ['rate', 'Курс', 'rate'], ['book', 'Во книгите', 'money'], ['new', 'По курсот', 'money'], ['diff', 'Разлика', 'money']],
            array_map(fn ($r) => ['fc' => Money::out($r['fc']), 'book' => Money::out($r['book']), 'new' => Money::out($r['new']), 'diff' => Money::out($r['diff'])] + $r, $x), ['partner' => 'Вкупно', 'diff' => Money::out(array_sum(array_column($x, 'diff')))]);
    }
}
