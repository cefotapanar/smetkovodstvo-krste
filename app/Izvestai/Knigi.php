<?php

namespace App\Izvestai;

use App\Actions\Reports\Card;
use App\Actions\Reports\JournalBook;
use App\Actions\Reports\Period;
use App\Actions\Reports\TrialBalance;
use App\Models\Account;
use App\Models\Firm;
use App\Models\JournalEntry;
use App\Models\Partner;
use App\Moduli\Obrasci;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

final class Knigi
{
    private const KARTICKA = [['date', 'Датум', 'date'], ['label', 'Налог'], ['doc_number', 'Документ'], ['description', 'Опис'], ['debit', 'Должи', 'money'], ['credit', 'Побарува', 'money'], ['balance', 'Салдо', 'money']];

    public static function bruto(Firm $f, array $p): Opis
    {
        $t = app(TrialBalance::class)->run($f, Period::fromInput($p['from'], $p['to']), $p['level']);

        return (new Opis('Бруто биланс'))->del([['code', 'Конто'], ['name', 'Назив'], ['opening_debit', 'Почетно должи', 'money'], ['opening_credit', 'Почетно побарува', 'money'],
            ['debit', 'Промет должи', 'money'], ['credit', 'Промет побарува', 'money'], ['total_debit', 'Вкупно должи', 'money'], ['total_credit', 'Вкупно побарува', 'money'],
            ['balance_debit', 'Салдо должи', 'money'], ['balance_credit', 'Салдо побарува', 'money']], $t['rows'], ['name' => 'Вкупно'] + $t['totals'])
            ->zabeleska($t['balanced'] ? 'Билансот е во рамнотежа.' : '⚠ Билансот НЕ е во рамнотежа — провери ја исправноста на книгите.');
    }

    public static function dnevnik(Firm $f, array $p): Opis
    {
        $j = app(JournalBook::class)->journal($f, Period::fromInput($p['from'], $p['to']));
        $r = [];
        foreach ($j['entries'] as $e) {
            $r[] = ['_b' => 1, 'seq' => $e['posting_seq'], 'date' => $e['date'], 'label' => $e['label'], 'opis' => $e['description'].($e['storno_of_id'] ? ' (сторно)' : '')];
            foreach ($e['lines'] as $l) {
                $r[] = ['konto' => $l['account']['code'], 'opis' => $l['partner']['name'] ?? $l['account']['name'], 'doc' => $l['doc_number'], 'debit' => $l['debit'], 'credit' => $l['credit']];
            }
        }

        return (new Opis('Дневник'))->del([['seq', 'Ред. бр.', 'int'], ['date', 'Датум', 'date'], ['label', 'Налог'], ['konto', 'Конто'], ['opis', 'Опис'], ['doc', 'Документ'], ['debit', 'Должи', 'money'], ['credit', 'Побарува', 'money']], $r,
            ['opis' => 'Вкупно'] + $j['totals']);
    }

    private static function karticka(Opis $o, array $c, ?string $naslov, bool $soKonto = false, bool $soPartner = false): void
    {
        $k = self::KARTICKA;
        if ($soKonto) {
            array_splice($k, 2, 0, [['konto', 'Конто']]);
        }
        if ($soPartner) {
            array_splice($k, 3, 0, [['partner_name', 'Партнер']]);
        }
        $r = [['_b' => 1, 'description' => 'Почетна состојба', 'debit' => $c['opening']['debit'], 'credit' => $c['opening']['credit'], 'balance' => $c['opening']['balance']]];
        foreach ($c['lines'] as $l) {
            $r[] = ['_entry' => $l['entry_id'], 'konto' => $l['account']['code'] ?? null, 'partner_name' => $l['partner']['name'] ?? null] + $l;
        }
        $o->del($k, $r, ['description' => 'Вкупно', 'debit' => $c['totals']['total_debit'], 'credit' => $c['totals']['total_credit'], 'balance' => $c['totals']['balance']], $naslov);
    }

    public static function glavna(Firm $f, array $p): Opis
    {
        $g = app(JournalBook::class)->generalLedger($f, Period::fromInput($p['from'], $p['to']), $p['account_id'] ? (int) $p['account_id'] : null);
        $o = new Opis('Главна книга');
        foreach ($g['accounts'] as $c) {
            self::karticka($o, $c, $c['account']['code'].' '.$c['account']['name'], false, true);
        }

        return $o;
    }

    public static function kartickaKonto(Firm $f, array $p): Opis
    {
        $a = Account::where('firm_id', $f->id)->findOrFail($p['account_id']);
        $o = new Opis('Картичка на конто');
        self::karticka($o, app(Card::class)->account($f, $a, Period::fromInput($p['from'], $p['to'])), null, $a->hasChildren(), true);

        return $o;
    }

    public static function kartickaPartner(Firm $f, array $p): Opis
    {
        $o = new Opis('Картичка на партнер');
        self::karticka($o, app(Card::class)->partner($f, Partner::where('firm_id', $f->id)->findOrFail($p['partner_id']), Period::fromInput($p['from'], $p['to'])), null, true);

        return $o;
    }

    public static function mesta(Firm $f, array $p): Opis
    {
        $rows = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->leftJoin('cost_centers as c', 'c.id', '=', 'l.cost_center_id')->where('e.firm_id', $f->id)->where('e.status', 'posted')->whereBetween('e.date', [$p['from'], $p['to']])
            ->where(fn ($q) => $q->where('a.code', 'like', '4%')->orWhere('a.code', 'like', '7%'))->where(fn ($q) => $q->whereNull('e.source_type')->orWhere('e.source_type', '!=', 'closing'))
            ->groupBy('c.name', 'a.code', 'a.name')->orderBy('c.name')->orderBy('a.code')->selectRaw('c.name as mesto, a.code, a.name, SUM(l.debit) d, SUM(l.credit) c')->get();
        $r = [];
        foreach ($rows->groupBy(fn ($x) => $x->mesto ?? 'Без место на трошок') as $m => $x) {
            $r[] = ['_b' => 1, 'name' => $m, 'saldo' => Money::out($x->sum(fn ($y) => Money::cents($y->d) - Money::cents($y->c)))];
            foreach ($x as $y) {
                $r[] = ['code' => $y->code, 'name' => $y->name, 'saldo' => Money::out(Money::cents($y->d) - Money::cents($y->c))];
            }
        }

        return (new Opis('Трошоци по место на трошок'))->del([['code', 'Конто'], ['name', 'Назив'], ['saldo', 'Трошок (−приход)', 'money']], $r);
    }

    /** За управителот: приходи, расходи и резултат по месец. */
    public static function rezultat(Firm $f, array $p): Opis
    {
        $rows = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.firm_id', $f->id)->where('e.status', 'posted')->where('e.year', $p['year'])->where(fn ($q) => $q->whereNull('e.source_type')->orWhere('e.source_type', '!=', 'closing'))
            ->where(fn ($q) => $q->where('a.code', 'like', '4%')->orWhere('a.code', 'like', '7%'))->groupBy('e.date', 'a.code')->selectRaw('e.date, a.code, SUM(l.credit) - SUM(l.debit) s')->get();
        $m = array_fill(1, 12, ['prihod' => 0, 'nabavna' => 0, 'troshoci' => 0]);
        foreach ($rows as $r) {
            $k = $r->code[0] === '4' ? 'troshoci' : (str_starts_with($r->code, '70') ? 'nabavna' : 'prihod');
            $m[(int) substr($r->date, 5, 2)][$k] += Money::cents($r->s);
        }
        $imi = ['Јануари', 'Февруари', 'Март', 'Април', 'Мај', 'Јуни', 'Јули', 'Август', 'Септември', 'Октомври', 'Ноември', 'Декември'];
        $out = [];
        $z = [0, 0, 0];
        foreach ($m as $i => $x) {
            $z = [$z[0] + $x['prihod'], $z[1] + $x['nabavna'], $z[2] + $x['troshoci']];
            $out[] = ['mesec' => $imi[$i - 1], 'prihod' => Money::out($x['prihod']), 'nabavna' => Money::out(-$x['nabavna']), 'troshoci' => Money::out(-$x['troshoci']), 'rezultat' => Money::out(array_sum($x))];
        }

        return (new Opis('Приходи, расходи и резултат по месеци'))->del([['mesec', 'Месец'], ['prihod', 'Приходи', 'money'], ['nabavna', 'Набавна вредност', 'money'], ['troshoci', 'Трошоци', 'money'], ['rezultat', 'Резултат', 'money']], $out,
            ['mesec' => 'Вкупно', 'prihod' => Money::out($z[0]), 'nabavna' => Money::out(-$z[1]), 'troshoci' => Money::out(-$z[2]), 'rezultat' => Money::out(array_sum($z))])
            ->zabeleska('Пред данок на добивка. Само прокнижени налози.');
    }

    public static function nalog(Firm $f, array $p): Opis
    {
        $e = JournalEntry::where('firm_id', $f->id)->with(['type', 'lines.account', 'lines.partner', 'lines.costCenter', 'vat.taxCode', 'creator', 'poster'])->findOrFail($p['id']);
        $o = new Opis('Налог за книжење '.$e->label(), $e->date->format('d.m.Y').($e->description ? ' · '.$e->description : '').($e->isPosted() ? '' : ' · НАЦРТ'));
        $o->del([['line_no', 'Р.бр.', 'int'], ['konto', 'Конто'], ['naziv', 'Назив'], ['partner', 'Партнер'], ['doc', 'Документ'], ['opis', 'Опис'], ['debit', 'Должи', 'money'], ['credit', 'Побарува', 'money']],
            $e->lines->map(fn ($l) => ['line_no' => $l->line_no, 'konto' => $l->account->code, 'naziv' => $l->account->name, 'partner' => $l->partner?->name, 'doc' => $l->doc_number, 'opis' => $l->description, 'debit' => (float) $l->debit, 'credit' => (float) $l->credit])->all(),
            ['naziv' => 'Вкупно', 'debit' => Money::out($e->lines->sum(fn ($l) => Money::cents($l->debit))), 'credit' => Money::out($e->lines->sum(fn ($l) => Money::cents($l->credit)))]);
        if ($e->vat->isNotEmpty()) {
            $o->del([['sifra', 'Шифра'], ['naziv', 'ДДВ'], ['base', 'Основа', 'money'], ['vat', 'ДДВ', 'money']], $e->vat->map(fn ($v) => ['sifra' => $v->taxCode->code, 'naziv' => $v->taxCode->name, 'base' => (float) $v->base, 'vat' => (float) $v->vat])->all(), null, 'ДДВ');
        }

        return $o->potpisi('Составил', 'Книжел', 'Одобрил');
    }
}
