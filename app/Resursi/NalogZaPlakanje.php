<?php

namespace App\Resursi;

use App\Exceptions\DocumentLocked;
use App\Models\PaymentOrder;
use App\Models\User;
use App\Moduli\Nalozi;
use App\Support\Transliterator;
use Illuminate\Validation\Rule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class NalogZaPlakanje extends Resurs
{
    public string $permission = 'payment_orders';

    public string $model = PaymentOrder::class;

    public array $actions = ['sent', 'unsent'];

    public array $collectionActions = ['preview-open', 'from-open', 'from-payroll', 'from-vat', 'preview-export'];

    public function query(Request $r): Builder
    {
        return parent::query($r)->with(['bankAccount', 'partner']);
    }

    public function filter(Builder $q, Request $r): Builder
    {
        return $this->period($q, $r)->when($r->query('status'), fn ($b, $v) => $b->where('status', $v === 'open' ? 'new' : $v))->when($r->query('form'), fn ($b, $v) => $b->where('form', $v))
            ->when(trim((string) $r->query('q')), fn ($b, $v) => $b->where(fn ($w) => Transliterator::bara($w, $v, ['recipient', 'purpose'])))->orderByDesc('date')->orderByDesc('id');
    }

    public function rules(Request $r, ?Model $m): array
    {
        return ['form' => ['required', Rule::in(['PP30', 'PP50', 'PP53'])], 'date' => $this->date(true), 'bank_account_id' => ['nullable', 'integer', $this->own('bank_accounts')],
            'partner_id' => ['nullable', 'integer', $this->own('partners')], 'recipient' => ['required', 'string', 'max:255'], 'recipient_place' => ['nullable', 'string', 'max:255'],
            'recipient_account' => ['required', 'string', 'max:34'], 'recipient_bank' => ['nullable', 'string', 'max:255'], 'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'], 'purpose' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:10'], 'reference_debit' => ['nullable', 'string', 'max:40'], 'reference_credit' => ['nullable', 'string', 'max:40'],
            'budget_account' => ['nullable', 'string', 'max:34'], 'budget_code' => ['nullable', 'string', 'max:20'], 'period' => ['nullable', 'string', 'max:20']];
    }

    public function attributes(): array
    {
        return ['form' => 'образец', 'date' => 'датум', 'recipient' => 'примач', 'recipient_account' => 'сметка на примачот', 'amount' => 'износ', 'purpose' => 'цел на дознаката'];
    }

    public function save(array $data, User $u, ?Model $m): Model
    {
        if ($m && $m->status !== 'new') {
            throw new DocumentLocked('Налогот е означен како пратен.');
        }

        return parent::save($data + ($m ? [] : ['created_by' => $u->id]), $u, $m);
    }

    public function delete(Model $m): void
    {
        if ($m->status !== 'new') {
            throw new DocumentLocked('Налогот е означен како пратен.');
        }
        $m->delete();
    }

    public function row(Model $m): array
    {
        return ['id' => $m->id, 'date' => self::d($m->date), 'bank_account' => $m->bankAccount?->name, 'partner' => self::partner($m->partner), 'amount' => (float) $m->amount, 'status_label' => $m->status === 'sent' ? 'Пратен' : 'Нов']
            + $m->only(['form', 'bank_account_id', 'partner_id', 'recipient', 'recipient_place', 'recipient_account', 'recipient_bank', 'purpose', 'code', 'reference_debit', 'reference_credit', 'budget_account', 'budget_code', 'period', 'source', 'status']);
    }

    public function name(Model $m): string
    {
        return $m->form.' '.$m->recipient;
    }

    public function doSent(PaymentOrder $m): PaymentOrder
    {
        $m->update(['status' => 'sent']);

        return $m;
    }

    public function doUnsent(PaymentOrder $m): PaymentOrder
    {
        $m->update(['status' => 'new']);

        return $m;
    }

    public function allPreviewOpen(Request $r): array
    {
        return ['data' => Nalozi::otvoreni($this->firm())];
    }

    public function allFromOpen(Request $r): array
    {
        $d = $r->validate(['line_ids' => ['required', 'array', 'max:500'], 'line_ids.*' => ['integer'], 'date' => $this->date(true), 'bank_account_id' => ['nullable', 'integer', $this->own('bank_accounts')]]);

        return Nalozi::odOtvoreni($this->firm(), $r->user(), $d['line_ids'], $d['date'], $d['bank_account_id'] ?? null);
    }

    public function allFromPayroll(Request $r): array
    {
        $d = $r->validate(['payroll_id' => ['required', 'integer', $this->own('payrolls')], 'date' => $this->date(true), 'bank_account_id' => ['nullable', 'integer', $this->own('bank_accounts')]]);

        return Nalozi::odPlata($this->firm(), $r->user(), $d['payroll_id'], $d['date'], $d['bank_account_id'] ?? null);
    }

    public function allFromVat(Request $r): array
    {
        $d = $r->validate(['filing_id' => ['required', 'integer', $this->own('filings')], 'date' => $this->date(true), 'bank_account_id' => ['nullable', 'integer', $this->own('bank_accounts')]]);

        return Nalozi::odDdv($this->firm(), $r->user(), $d['filing_id'], $d['date'], $d['bank_account_id'] ?? null);
    }

    public function allPreviewExport(Request $r): array
    {
        return ['content' => Nalozi::csv($this->firm(), $r->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['integer']])['ids'])];
    }
}
