<?php

namespace App\Moduli;

use App\Exceptions\DocumentLocked;
use App\Models\CashDesk;
use App\Models\CashVoucher;
use App\Models\Firm;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Благајна: уплатници и исплатници, состојба по ден, книжење на денот со еден налог. */
final class Blagajna
{
    /** Состојба на крај на денот: книжената на контото + непрокнижените налози до тогаш. */
    public static function sostojba(CashDesk $d, string $datum): int
    {
        $god = (int) substr($datum, 0, 4);
        $k = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.firm_id', $d->firm_id)->where('e.status', JournalEntry::POSTED)->where('e.year', $god)->where('e.date', '<=', $datum)
            ->where('l.account_id', $d->account_id)->selectRaw('SUM(l.debit) d, SUM(l.credit) c')->first();
        $c = Money::cents($k->d ?? 0) - Money::cents($k->c ?? 0);
        foreach (CashVoucher::where('cash_desk_id', $d->id)->where('status', 'new')->where('year', $god)->where('date', '<=', $datum)->get(['direction', 'amount']) as $v) {
            $c += ($v->direction === 'in' ? 1 : -1) * Money::cents($v->amount);
        }

        return $c;
    }

    public static function sledenBroj(CashDesk $d, int $god, string $nasoka): int
    {
        // Бравата е на благајната: два истовремени внеса инаку би добиле ист број.
        CashDesk::whereKey($d->id)->lockForUpdate()->first();

        return 1 + (int) CashVoucher::where('cash_desk_id', $d->id)->where('year', $god)->where('direction', $nasoka)->max('number');
    }

    /** @param iterable<CashVoucher> $vouchers */
    public static function stavki(CashDesk $d, iterable $vouchers): array
    {
        $lines = [];
        foreach ($vouchers as $v) {
            $opis = ($v->direction === 'in' ? 'Уплатница ' : 'Исплатница ').$v->number.' · '.$v->description;
            $vl = $v->direction === 'in';
            $lines[] = ['account_id' => $d->account_id, 'partner_id' => null, 'debit' => $vl ? $v->amount : '0', 'credit' => $vl ? '0' : $v->amount,
                'doc_number' => (string) $v->number, 'description' => $opis];
            $lines[] = ['account_id' => $v->account_id, 'partner_id' => $v->partner_id, 'cost_center_id' => $v->cost_center_id, 'debit' => $vl ? '0' : $v->amount,
                'credit' => $vl ? $v->amount : '0', 'doc_number' => $v->doc_number ?: (string) $v->number, 'description' => $opis, 'match_line_id' => $v->match_line_id];
        }

        return $lines;
    }

    public static function knizi(CashDesk $d, string $datum, User $user): JournalEntry
    {
        return DB::transaction(function () use ($d, $datum, $user) {
            \App\Actions\Ledger\Counters::lock(Firm::findOrFail($d->firm_id), 'chain');
            $v = CashVoucher::where('cash_desk_id', $d->id)->where('date', $datum)->where('status', 'new')->orderBy('direction')->orderBy('number')->lockForUpdate()->get();
            if ($v->isEmpty()) {
                throw new DocumentLocked('Нема непрокнижени уплатници и исплатници за тој ден.');
            }
            if (self::sostojba($d, $datum) < 0) {
                throw ValidationException::withMessages(['date' => 'Благајната би отишла во минус на тој ден — провери ги износите.']);
            }
            $firm = Firm::findOrFail($d->firm_id);
            $e = Knizi::nalog($firm, $user, 'БЛ', $datum, "{$d->name} — ".date('d.m.Y', strtotime($datum)), self::stavki($d, $v), [], 'cash', $v->first()->id);
            CashVoucher::whereIn('id', $v->pluck('id'))->update(['status' => 'posted', 'journal_entry_id' => $e->id]);

            return $e;
        }, 3);
    }
}
