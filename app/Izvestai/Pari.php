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
        $s = BankStatement::where('firm_id', $f->id)->with(['bankAccount', 'rows.account', 'rows.partner'])->findOrFail($p['id']);

        return (new Opis("Извод {$s->number}/{$s->year}", "{$s->bankAccount->name} · {$s->bankAccount->number} · ".date('d.m.Y', strtotime($s->date))))
            ->del([['konto', 'Конто'], ['partner', 'Партнер'], ['doc', 'Документ'], ['opis', 'Опис'], ['in', 'Уплата', 'money'], ['out', 'Исплата', 'money']], $s->rows->map(fn ($r) => ['konto' => $r->account?->code ?? '—', 'partner' => $r->partner?->name ?? $r->cp_name, 'doc' => $r->doc_number, 'opis' => $r->purpose,
                'in' => $r->direction === 'in' ? (float) $r->amount : null, 'out' => $r->direction === 'out' ? (float) $r->amount : null])->all(),
                ['opis' => 'Вкупно', 'in' => Money::out($s->rows->where('direction', 'in')->sum(fn ($r) => Money::cents($r->amount))), 'out' => Money::out($s->rows->where('direction', 'out')->sum(fn ($r) => Money::cents($r->amount)))], null,
                ['Почетна состојба: '.number_format((float) $s->opening, 2, ',', '.'), 'Крајна состојба: '.number_format((float) $s->closing, 2, ',', '.')]);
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

        return (new Opis('Пресметка на курсни разлики'))->del([['code', 'Конто'], ['partner', 'Партнер'], ['currency', 'Валута'], ['fc', 'Девизно салдо', 'money'], ['rate', 'Курс', 'rate'], ['book', 'Во книгите', 'money'], ['new', 'По курсот', 'money'], ['diff', 'Разлика', 'money']],
            array_map(fn ($r) => ['fc' => Money::out($r['fc']), 'book' => Money::out($r['book']), 'new' => Money::out($r['new']), 'diff' => Money::out($r['diff'])] + $r, $x), ['partner' => 'Вкупно', 'diff' => Money::out(array_sum(array_column($x, 'diff')))]);
    }
}
