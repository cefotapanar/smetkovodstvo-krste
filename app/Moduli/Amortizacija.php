<?php

namespace App\Moduli;

use App\Exceptions\DocumentLocked;
use App\Models\Account;
use App\Models\DepreciationLine;
use App\Models\DepreciationRun;
use App\Models\Firm;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Амортизација, праволиниски, на денови: од денот кога средството е спремно за
 * употреба до крајот на месецот на отуѓување (Уредба 277/2019). Две паралелни
 * пресметки: сметководствена (стапка на фирмата) и даночна (од Уредбата).
 */
final class Amortizacija
{
    /** Книжено до датумот, заедно со преземената состојба. @return array{0: int, 1: int} */
    public static function dosega(FixedAsset $a, ?string $do = null, ?int $bezRun = null): array
    {
        $r = DepreciationLine::where('fixed_asset_id', $a->id)
            ->whereHas('run', fn ($q) => $q->when($do, fn ($w) => $w->where('date_to', '<=', $do))->when($bezRun, fn ($w) => $w->where('id', '!=', $bezRun)))
            ->selectRaw('SUM(amount) a, SUM(tax_amount) t')->first();

        return [Money::cents($a->opening_accumulated) + Money::cents($r->a ?? 0), Money::cents($a->opening_tax_accumulated) + Money::cents($r->t ?? 0)];
    }

    /** @return array{days: int, amount: int, tax: int} */
    public static function za(FixedAsset $a, string $od, string $do, ?int $bezRun = null): array
    {
        $nula = ['days' => 0, 'amount' => 0, 'tax' => 0];
        if ($a->kind !== 'asset' || ! $a->in_use_from) {
            return $nula;
        }
        $pocetok = CarbonImmutable::parse($a->in_use_from);
        if ($a->opening_date && CarbonImmutable::parse($a->opening_date)->addDay()->gt($pocetok)) {
            $pocetok = CarbonImmutable::parse($a->opening_date)->addDay();
        }
        $pocetok = $pocetok->max(CarbonImmutable::parse($od));
        $kraj = CarbonImmutable::parse($do);
        if ($a->disposed_at) {
            $kraj = $kraj->min(CarbonImmutable::parse($a->disposed_at)->endOfMonth()->startOfDay());
        }
        if ($pocetok->gt($kraj)) {
            return $nula;
        }

        $denovi = (int) $pocetok->diffInDays($kraj) + 1;
        $vkGod = $pocetok->isLeapYear() ? 366 : 365;
        $osnova = Money::cents($a->cost) - Money::cents($a->residual);
        [$d, $dt] = self::dosega($a, null, $bezRun);
        $iznos = (int) round($osnova * (float) $a->rate / 100 * $denovi / $vkGod);
        $danocna = (int) round(Money::cents($a->cost) * (float) $a->tax_rate / 100 * $denovi / $vkGod);

        // Никогаш под остатокот на вредноста.
        return ['days' => $denovi, 'amount' => max(0, min($iznos, $osnova - $d)), 'tax' => max(0, min($danocna, Money::cents($a->cost) - $dt))];
    }

    public static function presmetaj(Firm $firm, User $user, string $od, string $do): DepreciationRun
    {
        if (substr($od, 0, 4) !== substr($do, 0, 4) || $od > $do) {
            throw ValidationException::withMessages(['date_to' => 'Периодот мора да е во рамки на една година.']);
        }

        return DB::transaction(function () use ($firm, $user, $od, $do) {
            if (DepreciationRun::where('firm_id', $firm->id)->where('status', '!=', 'disposal')->where('date_from', '<=', $do)->where('date_to', '>=', $od)->exists()) {
                throw ValidationException::withMessages(['date_from' => 'За дел од овој период амортизацијата е веќе пресметана.']);
            }
            $run = DepreciationRun::create(['firm_id' => $firm->id, 'date_from' => $od, 'date_to' => $do, 'created_by' => $user->id]);
            $vk = $vt = 0;
            foreach (FixedAsset::where('firm_id', $firm->id)->where('kind', 'asset')->where(fn ($q) => $q->whereNull('disposed_at')->orWhere('disposed_at', '>=', $od))->orderBy('inv_no')->get() as $a) {
                $x = self::za($a, $od, $do, $run->id);
                if ($x['amount'] === 0 && $x['tax'] === 0) {
                    continue;
                }
                $run->rows()->create(['fixed_asset_id' => $a->id, 'days' => $x['days'], 'rate' => $a->rate, 'amount' => Money::db($x['amount']), 'tax_amount' => Money::db($x['tax'])]);
                $vk += $x['amount'];
                $vt += $x['tax'];
            }
            if ($vk === 0 && $vt === 0) {
                throw ValidationException::withMessages(['date_from' => 'Нема средства за амортизација во овој период.']);
            }
            $run->update(['total' => Money::db($vk), 'tax_total' => Money::db($vt)]);

            return $run;
        });
    }

    /** Контото на исправка по видот на средството: 0131 → 0196, 011 → 0191 … */
    public static function ispravka(Firm $firm, Account $konto): Account
    {
        $mapa = ['0131' => '0196', '0130' => '0193', '011' => '0191', '012' => '0192', '013' => '0193', '014' => '0194', '015' => '0195', '02' => '029', '00' => '009'];
        foreach ($mapa as $p => $k) {
            if (str_starts_with($konto->code, $p) && ($a = Account::where('firm_id', $firm->id)->where('code', $k)->first())) {
                return $a;
            }
        }

        return Konta::account($firm, 'sredstva', 'ispravka');
    }

    public static function stavki(DepreciationRun $run): array
    {
        $firm = Firm::findOrFail($run->firm_id);
        $trosok = Konta::id($firm, 'sredstva', 'amortizacija');
        $z = [];
        foreach ($run->rows()->with('asset.account')->get() as $l) {
            $a = $l->asset;
            $d = ($a->expense_account_id ?? $trosok).'|'.$a->cost_center_id;
            $k = $a->acc_account_id ?? self::ispravka($firm, $a->account)->id;
            $c = Money::cents($l->amount);
            $z['d'][$d] = ($z['d'][$d] ?? 0) + $c;
            $z['k'][$k] = ($z['k'][$k] ?? 0) + $c;
        }
        $opis = 'Амортизација '.date('d.m.Y', strtotime($run->date_from)).' – '.date('d.m.Y', strtotime($run->date_to));
        $lines = [];
        foreach ($z['d'] ?? [] as $key => $c) {
            [$konto, $cc] = explode('|', $key);
            $lines[] = ['account_id' => (int) $konto, 'partner_id' => null, 'cost_center_id' => $cc === '' ? null : (int) $cc, 'debit' => Money::db($c), 'credit' => '0', 'description' => $opis];
        }
        foreach ($z['k'] ?? [] as $konto => $c) {
            $lines[] = ['account_id' => (int) $konto, 'partner_id' => null, 'debit' => '0', 'credit' => Money::db($c), 'description' => $opis];
        }

        return array_values(array_filter($lines, fn ($l) => $l['debit'] !== '0.00' && $l['credit'] !== '0.00'));
    }

    public static function knizi(DepreciationRun $run, User $user): JournalEntry
    {
        return DB::transaction(function () use ($run, $user) {
            \App\Actions\Ledger\Counters::lock(Firm::findOrFail($run->firm_id), 'chain');
            $run = DepreciationRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($run->status !== 'new') {
                throw new DocumentLocked('Амортизацијата е веќе прокнижена.');
            }
            $e = Knizi::nalog(Firm::findOrFail($run->firm_id), $user, 'ОС', substr($run->date_to, 0, 10), 'Амортизација до '.date('d.m.Y', strtotime($run->date_to)), self::stavki($run), [], 'depreciation', $run->id);
            $run->update(['status' => 'posted', 'journal_entry_id' => $e->id]);

            return $e;
        }, 3);
    }

    /**
     * Расход/продажба/кусок: набавната вредност и исправката излегуваат од
     * книгите, остатокот е расход (460). Продажната цена оди со излезна фактура
     * (ставка „Основно средство“, 744) — таму е и ДДВ-то.
     */
    public static function otugji(FixedAsset $a, User $user, string $datum, string $vid, ?string $iznos): JournalEntry
    {
        return DB::transaction(function () use ($a, $user, $datum, $vid, $iznos) {
            \App\Actions\Ledger\Counters::lock(Firm::findOrFail($a->firm_id), 'chain');
            $a = FixedAsset::whereKey($a->id)->lockForUpdate()->with('account')->firstOrFail();
            if ($a->status !== 'active') {
                throw new DocumentLocked('Средството е веќе отуѓено.');
            }
            if ($datum < substr($a->acquired_at, 0, 10)) {
                throw ValidationException::withMessages(['disposed_at' => 'Датумот е пред набавката.']);
            }
            $firm = Firm::findOrFail($a->firm_id);
            $a->update(['disposed_at' => $datum, 'disposal_kind' => $vid, 'disposal_amount' => $iznos, 'status' => 'disposed']);

            $kraj = CarbonImmutable::parse($datum)->endOfMonth()->toDateString();
            if (DepreciationLine::where('fixed_asset_id', $a->id)->whereHas('run', fn ($q) => $q->where('date_to', '>', $kraj))->exists()) {
                throw ValidationException::withMessages(['disposed_at' => 'Амортизацијата е веќе пресметана и по овој месец — прво врати ја таа пресметка.']);
            }
            $ima = DepreciationRun::where('firm_id', $firm->id)->where('status', 'posted')->max('date_to');
            $od = $ima ? CarbonImmutable::parse($ima)->addDay()->max(CarbonImmutable::create((int) substr($datum, 0, 4), 1, 1))->toDateString() : substr($datum, 0, 4).'-01-01';
            // Амортизацијата од последната пресметка до крајот на месецот на отуѓување — во ист налог.
            $posledna = $a->kind === 'asset' ? self::za($a, $od, $kraj) : ['days' => 0, 'amount' => 0, 'tax' => 0];
            [$d] = self::dosega($a);
            $ispravka = $a->kind === 'asset' ? ($a->acc_account_id ?? self::ispravka($firm, $a->account)->id) : null;
            $opis = ['sale' => 'Продажба', 'scrap' => 'Расходување', 'shortage' => 'Кусок'][$vid].' на средство '.$a->inv_no.' '.$a->name;
            $red = fn ($k, $dd, $c) => ['account_id' => $k, 'partner_id' => null, 'cost_center_id' => null, 'debit' => Money::db($dd), 'credit' => Money::db($c), 'doc_number' => $a->inv_no, 'description' => mb_substr($opis, 0, 255)];
            $cena = Money::cents($a->cost);
            $lines = [];
            if ($posledna['amount'] > 0) {
                $lines[] = ['cost_center_id' => $a->cost_center_id] + $red($a->expense_account_id ?? Konta::id($firm, 'sredstva', 'amortizacija'), $posledna['amount'], 0);
                $lines[] = $red($ispravka, 0, $posledna['amount']);
                $run = DepreciationRun::create(['firm_id' => $firm->id, 'date_from' => $od, 'date_to' => $kraj, 'total' => Money::db($posledna['amount']), 'tax_total' => Money::db($posledna['tax']), 'status' => 'disposal', 'created_by' => $user->id]);
                $run->rows()->create(['fixed_asset_id' => $a->id, 'days' => $posledna['days'], 'rate' => $a->rate, 'amount' => Money::db($posledna['amount']), 'tax_amount' => Money::db($posledna['tax'])]);
            }
            $vkupno = $a->kind === 'asset' ? $d + $posledna['amount'] : 0;
            if ($vkupno > 0) {
                $lines[] = $red($ispravka, $vkupno, 0);
            }
            if ($cena - $vkupno > 0) {
                $lines[] = $red($a->kind === 'small' ? Konta::id($firm, 'sredstva', 'siten_trosok') : Konta::id($firm, 'sredstva', 'zaguba'), $cena - $vkupno, 0);
            }
            $lines[] = $red($a->account_id, 0, $cena);

            $e = Knizi::nalog($firm, $user, 'ОС', $datum, $opis, $lines, [], 'asset', $a->id);
            $a->update(['journal_entry_id' => $e->id]);
            if (isset($run)) {
                $run->update(['journal_entry_id' => $e->id]);
            }

            return $e;
        }, 3);
    }
}
