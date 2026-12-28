<?php

namespace App\Moduli;

use App\Actions\Ledger\OpenItems;
use App\Exceptions\DocumentLocked;
use App\Models\BankAccount;
use App\Models\BankRule;
use App\Models\BankStatement;
use App\Models\Firm;
use App\Models\JournalEntry;
use App\Models\Partner;
use App\Models\PartnerAccount;
use App\Models\User;
use App\Support\Money;
use App\Support\Mt940Parser;
use App\Support\Smetka;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Изводи: увоз MT940 со предлог за контирање, проверка на салдото, книжење. */
final class Banka
{
    /** Трезор (ДДВ, данок, придонеси) — една сметка за СИТЕ давачки, никогаш не се учи за клиент. */
    private const TREZOR = '100000000063095';

    public static function save(Firm $firm, User $user, array $data, ?BankStatement $s = null): BankStatement
    {
        if ($s && $s->status !== 'new') {
            throw new DocumentLocked('Изводот е прокнижен — прво сторнирај го налогот.');
        }

        return DB::transaction(function () use ($firm, $user, $data, $s) {
            $s ??= new BankStatement(['firm_id' => $firm->id, 'created_by' => $user->id]);
            $s->fill(array_intersect_key($data, array_flip(['bank_account_id', 'number', 'date', 'opening', 'closing', 'rate', 'source'])));
            $s->year = (int) substr((string) $s->date, 0, 4);
            $valuta = BankAccount::whereKey($s->bank_account_id)->value('currency') ?: 'MKD';
            if ($valuta === 'MKD') {
                $s->rate = 1;
            } elseif (! $s->rate || (float) $s->rate == 1.0) {
                // Без курс девизниот извод би се книжел 1 : 1 — милион пати поопасно од порака.
                $den = substr((string) $s->date, 0, 10);
                $s->rate = Kursevi::zaIliPovlechi($valuta, $den)
                    ?? throw ValidationException::withMessages(['rate' => "Нема курс за {$valuta} на ".date('d.m.Y', strtotime($den)).' — внеси го рачно.']);
            }
            if (BankStatement::where('bank_account_id', $s->bank_account_id)->where('year', $s->year)->where('number', $s->number)
                ->when($s->id, fn ($q) => $q->where('id', '!=', $s->id))->exists()) {
                throw ValidationException::withMessages(['number' => "Извод {$s->number}/{$s->year} за оваа сметка веќе постои."]);
            }
            $s->save();

            if (array_key_exists('rows', $data)) {
                $s->rows()->delete();
                $rows = $data['rows'] ?? [];
                ksort($rows);
                $no = 0;
                foreach ($rows as $r) {
                    $r['amount'] = Money::db(Money::cents($r['amount']));
                    $s->rows()->create(['line_no' => ++$no] + array_intersect_key($r, array_flip(['direction', 'amount', 'account_id', 'partner_id',
                        'cost_center_id', 'doc_number', 'match_line_id', 'purpose', 'code', 'cp_name', 'cp_account', 'reference'])));
                    self::nauci($firm, $r['partner_id'] ?? null, $r['cp_account'] ?? null);
                }
                $s->unsetRelation('rows');
            }

            return $s;
        });
    }

    private static function nauci(Firm $firm, ?int $partner, ?string $smetka): void
    {
        $smetka = Smetka::domashna($smetka);
        if ($partner && strlen($smetka) >= 10 && $smetka !== self::TREZOR) {
            PartnerAccount::firstOrCreate(['firm_id' => $firm->id, 'number' => $smetka], ['partner_id' => $partner]);
        }
    }

    /** @return array{created: list<int>, skipped: list<string>} */
    public static function uvezi(Firm $firm, User $user, string $raw): array
    {
        $izvodi = (new Mt940Parser)->parse($raw);
        if ($izvodi === []) {
            throw ValidationException::withMessages(['raw' => 'Во датотеката нема ниту еден извод (MT940).']);
        }
        $novi = $preskok = [];
        foreach ($izvodi as $i) {
            $ba = BankAccount::where('firm_id', $firm->id)->where('number', $i['account'])->first();
            $ime = "Извод {$i['izvod_broj']} од {$i['date']}";
            if (! $ba) {
                $preskok[] = "$ime: сметката {$i['account']} ја нема во „Банкарски сметки“.";

                continue;
            }
            $god = (int) substr((string) $i['date'], 0, 4);
            if (BankStatement::where('bank_account_id', $ba->id)->where('year', $god)->where('number', $i['izvod_broj'])->exists()) {
                $preskok[] = "$ime: веќе е внесен.";

                continue;
            }
            $rows = array_map(function ($e) use ($firm) {
                $r = ['direction' => $e['dc'] === 'C' ? 'in' : 'out', 'amount' => Money::db(Money::cents($e['amount'])), 'purpose' => $e['purpose'],
                    'code' => $e['code'], 'cp_name' => $e['cp_name'], 'cp_account' => $e['cp_account'], 'reference' => $e['bank_ref']];

                return self::predlog($firm, $r) + $r;
            }, $i['entries']);
            $novi[] = self::save($firm, $user, [
                'bank_account_id' => $ba->id, 'number' => $i['izvod_broj'], 'date' => $i['date'], 'opening' => $i['opening'] ?? 0,
                'closing' => $i['closing'] ?? 0, 'rate' => null, 'source' => 'mt940', 'rows' => $rows,
            ])->id;
        }

        return ['created' => $novi, 'skipped' => $preskok];
    }

    /** Конто/клиент/фактура за ставка: правило на фирмата → сметка → име → вграденото. */
    public static function predlog(Firm $firm, array $r): array
    {
        $tekst = mb_strtoupper(($r['purpose'] ?? '').' '.($r['cp_name'] ?? ''));
        foreach (BankRule::where('firm_id', $firm->id)->orderBy('sort')->orderBy('id')->get() as $p) {
            if ($p->direction && $p->direction !== $r['direction']) {
                continue;
            }
            $vo = mb_strtoupper((string) match ($p->field) {
                'name' => $r['cp_name'] ?? '', 'code' => $r['code'] ?? '', 'account' => $r['cp_account'] ?? '', default => $r['purpose'] ?? '' });
            if ($vo !== '' && str_contains($vo, mb_strtoupper($p->contains))) {
                $out = ['account_id' => $p->account_id, 'partner_id' => $p->partner_id];

                return $p->partner_id ? self::faktura($firm, $out, $r) : $out;
            }
        }

        $konto = fn (string $slot) => ['account_id' => Konta::id($firm, 'banka', $slot), 'partner_id' => null];
        if ($r['direction'] === 'out' && (($r['code'] ?? '') === '666' || str_contains($tekst, 'ПРОВИЗИ'))) {
            return $konto('provizija');
        }
        if ($r['direction'] === 'out' && preg_match('/(^|[^\p{L}])ДДВ([^\p{L}]|$)/u', $tekst)) {
            return $konto('ddv');
        }
        if ($r['direction'] === 'in' && preg_match('/ПОС ТЕРМИНАЛ|ПОС УРЕД/u', $tekst)) {
            return $konto('karticki');
        }
        if ($r['direction'] === 'in' && (in_array($r['code'] ?? '', ['800', 'CASH'], true) || preg_match('/ДНЕВЕН ПРОМЕТ|ДНЕВЕН ПАЗАР|NLBSF|ЦДС/u', $tekst))) {
            return $konto('pazar');
        }

        $p = PartnerAccount::where('firm_id', $firm->id)->where('number', Smetka::domashna($r['cp_account'] ?? ''))->value('partner_id')
            ?? self::poIme($firm, $r['cp_name'] ?? null);
        if (! $p) {
            return ['account_id' => null, 'partner_id' => null];
        }

        return self::faktura($firm, ['account_id' => Konta::id($firm, 'banka', $r['direction'] === 'in' ? 'kupuvac' : 'dobavuvac'), 'partner_id' => $p], $r);
    }

    private static function poIme(Firm $firm, ?string $ime): ?int
    {
        $cisto = fn ($s) => trim(preg_replace('/[^\p{L}\d]+/u', ' ', preg_replace('/\b(ДООЕЛ|ДОО|АД|ТП|ДПТУ|ДТУ|СКОПЈЕ|ЕКСПОРТ|ИМПОРТ|УВОЗ|ИЗВОЗ)\b/u', ' ', mb_strtoupper((string) $s))));
        $n = $cisto($ime);
        if (mb_strlen($n) < 4) {
            return null;
        }
        // Само точно едно совпаѓање — „АГРО“ што одговара на тројца не е предлог туку грешка.
        $najdeni = Partner::where('firm_id', $firm->id)->where('is_active', true)->get(['id', 'name'])->filter(fn ($p) => $cisto($p->name) === $n);

        return $najdeni->count() === 1 ? $najdeni->first()->id : null;
    }

    /** Отворена фактура: бројот да е во описот, или точно една со ист износ. */
    private static function faktura(Firm $firm, array $out, array $r): array
    {
        if (! $out['account_id']) {
            return $out;
        }
        $znak = $r['direction'] === 'in' ? 1 : -1;
        $iznos = Money::cents($r['amount']);
        $otvoreni = app(OpenItems::class)->list($firm, $out['partner_id'], $out['account_id'])->filter(fn ($o) => $o['remaining'] * $znak > 0);
        $broj = $otvoreni->first(fn ($o) => $o['doc_number'] && mb_strlen($o['doc_number']) >= 3 && str_contains(mb_strtoupper((string) $r['purpose']), mb_strtoupper($o['doc_number'])));
        $isti = $otvoreni->filter(fn ($o) => abs(Money::cents($o['remaining'])) === $iznos);
        $o = $broj ?? ($isti->count() === 1 ? $isti->first() : null);

        return $o ? $out + ['match_line_id' => $o['line_id'], 'doc_number' => $o['doc_number']] : $out;
    }

    /** Почетна + уплати − исплати треба да е крајна; разликата значи дека фали ставка. */
    public static function razlika(BankStatement $s): int
    {
        $c = Money::cents($s->opening);
        foreach ($s->rows as $r) {
            $c += ($r->direction === 'in' ? 1 : -1) * Money::cents($r->amount);
        }

        return Money::cents($s->closing) - $c;
    }

    /** @return list<array<string, mixed>> */
    public static function stavki(BankStatement $s): array
    {
        $s->loadMissing('rows', 'bankAccount');
        $firm = Firm::findOrFail($s->firm_id);
        $valuta = $s->bankAccount->currency;
        $kurs = $valuta === 'MKD' ? 1.0 : (float) $s->rate;
        $den = fn (int $c) => (int) round($c * $kurs);
        $lines = [];
        $vkupno = ['in' => 0, 'out' => 0];
        $fc = ['in' => 0, 'out' => 0];
        foreach ($s->rows as $r) {
            if (! $r->account_id) {
                throw ValidationException::withMessages(['rows' => "Ставка {$r->line_no} ({$r->cp_name}) нема конто."]);
            }
            $c = Money::cents($r->amount);
            $m = $den($c);
            $vkupno[$r->direction] += $m;
            $fc[$r->direction] += $c;
            $l = ['account_id' => $r->account_id, 'partner_id' => $r->partner_id, 'cost_center_id' => $r->cost_center_id, 'doc_number' => $r->doc_number,
                'debit' => Money::db($r->direction === 'out' ? $m : 0), 'credit' => Money::db($r->direction === 'in' ? $m : 0),
                'description' => trim(($r->cp_name && ! $r->partner_id ? $r->cp_name.' · ' : '').$r->purpose) ?: null, 'match_line_id' => $r->match_line_id];
            if ($valuta !== 'MKD') {
                $l += ['currency' => $valuta, 'fc_amount' => Money::db($r->direction === 'out' ? $c : -$c)];
            }
            $lines[] = $l;
        }
        $konto = $s->bankAccount->account_id;
        foreach (['out' => 'credit', 'in' => 'debit'] as $n => $strana) {
            if ($vkupno[$n] !== 0) {
                $l = ['account_id' => $konto, 'partner_id' => null, 'debit' => '0', 'credit' => '0', 'doc_number' => $s->number,
                    'description' => ($n === 'in' ? 'Уплати' : 'Исплати')." по извод {$s->number}"];
                $l[$strana] = Money::db($vkupno[$n]);
                if ($valuta !== 'MKD') {
                    $l += ['currency' => $valuta, 'fc_amount' => Money::db($n === 'in' ? $fc[$n] : -$fc[$n])];
                }
                array_unshift($lines, $l);
            }
        }

        return $lines;
    }

    public static function post(BankStatement $s, User $user): JournalEntry
    {
        return DB::transaction(function () use ($s, $user) {
            \App\Actions\Ledger\Counters::lock(Firm::findOrFail($s->firm_id), 'chain');
            $s = BankStatement::whereKey($s->id)->lockForUpdate()->firstOrFail();
            if ($s->status !== 'new') {
                throw new DocumentLocked('Изводот е веќе прокнижен.');
            }
            if (($r = self::razlika($s)) !== 0) {
                throw ValidationException::withMessages(['closing' => 'Салдото не се совпаѓа: почетна + уплати − исплати се разликува од крајната за '.number_format($r / 100, 2, ',', '.').'.']);
            }
            $firm = Firm::findOrFail($s->firm_id);
            $e = Knizi::nalog($firm, $user, 'ИЗ', substr((string) $s->date, 0, 10), "Извод {$s->number} — {$s->bankAccount->name}", self::stavki($s), [], 'statement', $s->id);
            $s->update(['status' => 'posted', 'journal_entry_id' => $e->id]);

            return $e;
        }, 3);
    }
}
