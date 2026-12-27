<?php

namespace App\Moduli;

use App\Models\BankAccount;
use App\Models\Filing;
use App\Models\Firm;
use App\Models\Partner;
use App\Models\PartnerAccount;
use App\Models\PaymentOrder;
use App\Models\Payroll;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Налози за плаќање од отворени обврски, плата и ДДВ. Плаќањето го прави човекот во е-банка. */
final class Nalozi
{
    /** Обврски за плаќање, без тие за кои веќе има налог. */
    public static function otvoreni(Firm $firm): array
    {
        $ima = PaymentOrder::where('firm_id', $firm->id)->where('source', 'like', 'line:%')->pluck('source')->flip();
        $smetki = PartnerAccount::where('firm_id', $firm->id)->get()->groupBy('partner_id');
        $out = [];
        foreach (Naplata::otvoreni($firm, 'payable') as $r) {
            if ($r->ostatok < 0) {
                $out[] = ['line_id' => $r->id, 'partner_id' => $r->partner_id, 'partner' => $r->partner, 'doc_number' => $r->doc_number, 'due_date' => $r->dospeva, 'amount' => Money::out(-$r->ostatok),
                    'account' => $smetki->get($r->partner_id)?->last()?->number, 'has_order' => isset($ima['line:'.$r->id])];
            }
        }
        usort($out, fn ($a, $b) => strcmp($a['due_date'], $b['due_date']));

        return $out;
    }

    private static function smetka(Firm $firm, ?int $id): ?int
    {
        return $id ?? BankAccount::where('firm_id', $firm->id)->where('is_active', true)->where('currency', 'MKD')->orderBy('id')->value('id');
    }

    public static function odOtvoreni(Firm $firm, User $user, array $lineIds, string $datum, ?int $smetka): array
    {
        $site = array_column(self::otvoreni($firm), null, 'line_id');
        $izbor = array_filter(array_map(fn ($i) => $site[$i] ?? null, $lineIds), fn ($x) => $x !== null && ! $x['has_order']);
        if ($izbor === []) {
            throw ValidationException::withMessages(['line_ids' => 'Избраните ставки се платени или веќе имаат налог.']);
        }
        $n = 0;
        $bez = [];
        DB::transaction(function () use ($firm, $user, $izbor, $datum, $smetka, &$n, &$bez) {
            foreach ($izbor as $x) {
                if (! $x['account']) {
                    $bez[] = $x['partner'];

                    continue;
                }
                $p = Partner::findOrFail($x['partner_id']);
                PaymentOrder::create(['firm_id' => $firm->id, 'form' => 'PP30', 'date' => $datum, 'bank_account_id' => self::smetka($firm, $smetka), 'partner_id' => $p->id, 'recipient' => $p->name, 'recipient_place' => $p->city, 'recipient_account' => $x['account'],
                    'amount' => $x['amount'], 'purpose' => 'Фактура '.$x['doc_number'], 'reference_credit' => mb_substr((string) $x['doc_number'], 0, 40), 'source' => 'line:'.$x['line_id'], 'created_by' => $user->id]);
                $n++;
            }
        });

        return ['message' => "Направени налози: {$n}.".($bez ? ' Без сметка на примачот: '.implode(', ', array_unique($bez)).'.' : ''), 'created' => $n];
    }

    private static function dvapati(Firm $firm, string $source): void
    {
        if (PaymentOrder::where('firm_id', $firm->id)->where('source', $source)->exists()) {
            throw ValidationException::withMessages(['date' => 'За ова веќе има налози за плаќање.']);
        }
    }

    public static function odPlata(Firm $firm, User $user, int $payrollId, string $datum, ?int $smetka): array
    {
        $p = Payroll::where('firm_id', $firm->id)->with('rows.employee')->findOrFail($payrollId);
        self::dvapati($firm, "payroll:{$p->id}");
        $per = sprintf('%02d/%d', $p->month, $p->year);
        $bez = [];
        $n = 0;
        DB::transaction(function () use ($firm, $user, $p, $datum, $smetka, $per, &$bez, &$n) {
            $osnova = ['firm_id' => $firm->id, 'date' => $datum, 'bank_account_id' => self::smetka($firm, $smetka), 'source' => "payroll:{$p->id}", 'created_by' => $user->id, 'period' => $per];
            foreach ($p->rows->sortBy('employee.name') as $i) {
                if (Money::cents($i->payable) <= 0) {
                    continue;
                }
                if (! $i->employee->bank_account) {
                    $bez[] = $i->employee->name;

                    continue;
                }
                PaymentOrder::create($osnova + ['form' => 'PP30', 'recipient' => $i->employee->name, 'recipient_account' => $i->employee->bank_account, 'recipient_bank' => $i->employee->bank, 'amount' => $i->payable, 'purpose' => "Плата за {$per}"]);
                $n++;
            }
            // Збирниот налог за придонеси и данок: сметката и шифрите ги дава прифатената МПИН декларација.
            PaymentOrder::create($osnova + ['form' => 'PP53', 'recipient' => 'Трезорска сметка — придонеси и персонален данок', 'recipient_account' => 'од МПИН', 'amount' => Money::db(Money::cents($p->contributions) + Money::cents($p->tax)), 'purpose' => "Придонеси и персонален данок {$per}"]);
            $n++;
        });

        return ['message' => "Направени налози: {$n}.".($bez ? ' Без сметка: '.implode(', ', $bez).'.' : '').' Сметката и шифрите на ПП53 препиши ги од прифатената МПИН.', 'created' => $n];
    }

    public static function odDdv(Firm $firm, User $user, int $filingId, string $datum, ?int $smetka): array
    {
        $f = Filing::where('firm_id', $firm->id)->where('form', 'ddv04')->where('status', 'posted')->findOrFail($filingId);
        $iznos = (int) (array_column($f->data['fields'] ?? [], 'value', 'field')['31'] ?? 0);
        if ($iznos <= 0) {
            throw ValidationException::withMessages(['filing_id' => 'По оваа пријава нема обврска за плаќање.']);
        }
        self::dvapati($firm, "filing:{$f->id}");
        PaymentOrder::create(['firm_id' => $firm->id, 'form' => 'PP50', 'date' => $datum, 'bank_account_id' => self::smetka($firm, $smetka), 'recipient' => 'УЈП — данок на додадена вредност', 'recipient_account' => 'од е-Даноци', 'amount' => $iznos,
            'purpose' => "ДДВ за {$f->period}", 'period' => $f->period, 'source' => "filing:{$f->id}", 'created_by' => $user->id]);

        return ['message' => 'Направен е налог ПП50. Уплатната сметка и приходната шифра препиши ги од е-Даноци.', 'created' => 1];
    }

    /** Табела за увоз/препис во е-банка. Обликот зависи од банката — затоа обичен CSV. */
    public static function csv(Firm $firm, array $ids): string
    {
        $r = [['Образец', 'Датум', 'Сметка на налогодавач', 'Примач', 'Место', 'Сметка на примач', 'Банка', 'Износ', 'Цел', 'Шифра', 'Повикување задолжување', 'Повикување одобрување', 'Уплатна сметка', 'Приходна шифра', 'Период']];
        foreach (PaymentOrder::where('firm_id', $firm->id)->whereIn('id', $ids)->with('bankAccount')->orderBy('id')->get() as $x) {
            $r[] = [$x->form, substr($x->date, 0, 10), $x->bankAccount?->number, $x->recipient, $x->recipient_place, $x->recipient_account, $x->recipient_bank, number_format((float) $x->amount, 2, '.', ''), $x->purpose, $x->code, $x->reference_debit, $x->reference_credit, $x->budget_account, $x->budget_code, $x->period];
        }

        return "\xEF\xBB\xBF".implode("\r\n", array_map(fn ($l) => implode(';', array_map(fn ($v) => preg_match('/[;"\r\n]/', (string) $v) ? '"'.str_replace('"', '""', (string) $v).'"' : (string) $v, $l)), $r))."\r\n";
    }
}
