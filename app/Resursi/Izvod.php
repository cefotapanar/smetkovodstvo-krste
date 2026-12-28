<?php

namespace App\Resursi;

use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\User;
use App\Moduli\Banka;
use App\Moduli\Knizi;
use App\Moduli\Kursevi;
use App\Support\Money;
use App\Support\Transliterator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class Izvod extends Resurs
{
    public string $permission = 'bank';

    public string $model = BankStatement::class;

    public array $actions = ['preview', 'post'];

    public array $collectionActions = ['import'];

    public function query(Request $r): Builder
    {
        return parent::query($r)->with(['bankAccount', 'entry.type', 'rows']);
    }

    public function filter(Builder $q, Request $r): Builder
    {
        return $this->period($q, $r)->when($r->query('bank_account_id'), fn ($b, $v) => $b->where('bank_account_id', (int) $v))
            ->when($r->query('status'), fn ($b, $v) => $b->where('status', $v === 'open' ? 'new' : $v))
            ->when(trim((string) $r->query('q')), fn ($b, $v) => $b->where(fn ($w) => $w->where('number', $v)
                ->orWhereHas('rows', fn ($x) => $x->where(fn ($y) => Transliterator::bara($y, $v, ['purpose', 'cp_name'])))))
            ->orderByDesc('date')->orderByDesc('id');
    }

    public function filters(Request $r): array
    {
        return ['bank_accounts' => BankAccount::ofFirm()->orderBy('name')->get()->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'number' => $b->number, 'currency' => $b->currency])->all()];
    }

    public function rules(Request $r, ?Model $m): array
    {
        return [
            'bank_account_id' => ['required', 'integer', $this->own('bank_accounts')], 'number' => ['required', 'string', 'max:20'],
            'date' => $this->date(true), 'opening' => $this->money(true), 'closing' => $this->money(true), 'rate' => ['nullable', 'numeric', 'gt:0'],
            'rows' => ['required', 'array', 'min:1', 'max:1000'],
            'rows.*.direction' => ['required', Rule::in(['in', 'out'])],
            'rows.*.amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'rows.*.account_id' => ['nullable', 'integer', $this->own('accounts')],
            'rows.*.partner_id' => ['nullable', 'integer', $this->own('partners')],
            'rows.*.cost_center_id' => ['nullable', 'integer', $this->own('cost_centers')],
            'rows.*.match_line_id' => ['nullable', 'integer'],
            'rows.*.doc_number' => ['nullable', 'string', 'max:50'], 'rows.*.purpose' => ['nullable', 'string', 'max:500'],
            'rows.*.code' => ['nullable', 'string', 'max:10'], 'rows.*.cp_name' => ['nullable', 'string', 'max:255'],
            'rows.*.cp_account' => ['nullable', 'string', 'max:34'], 'rows.*.reference' => ['nullable', 'string', 'max:60'],
        ];
    }

    public function attributes(): array
    {
        return ['bank_account_id' => 'банкарска сметка', 'number' => 'број на извод', 'date' => 'датум', 'opening' => 'почетна состојба', 'closing' => 'крајна состојба',
            'rows' => 'ставки', 'rows.*.amount' => 'износ', 'rows.*.direction' => 'насока', 'rows.*.account_id' => 'конто', 'rows.*.partner_id' => 'клиент'];
    }

    public function save(array $data, User $u, ?Model $m): Model
    {
        return Banka::save($this->firm(), $u, $data, $m);
    }

    public function row(Model $m): array
    {
        $in = $m->rows->where('direction', 'in')->sum(fn ($x) => Money::cents($x->amount));
        $out = $m->rows->where('direction', 'out')->sum(fn ($x) => Money::cents($x->amount));

        return ['id' => $m->id, 'bank_account_id' => $m->bank_account_id, 'bank_account' => $m->bankAccount->name, 'currency' => $m->bankAccount->currency,
            'number' => $m->number, 'date' => self::d($m->date), 'opening' => (float) $m->opening, 'closing' => (float) $m->closing, 'rate' => (float) $m->rate,
            'in' => Money::out($in), 'out' => Money::out($out), 'difference' => Money::out(Banka::razlika($m)),
            'unassigned' => $m->rows->whereNull('account_id')->count(), 'source' => $m->source, 'status' => $m->status,
            'status_label' => $m->status === 'posted' ? 'Прокнижен' : 'Непрокнижен', 'entry' => self::nalog($m)];
    }

    public function full(Model $m): array
    {
        $m->load(['rows.account', 'rows.partner', 'rows.costCenter']);

        return $this->row($m) + ['rate_note' => $m->bankAccount->currency === 'MKD' ? null : Kursevi::opis($m->bankAccount->currency, (float) $m->rate, substr((string) $m->date, 0, 10)), 'rows' => $m->rows->map(fn ($x) => [
            'direction' => $x->direction, 'amount' => (float) $x->amount, 'account_id' => $x->account_id, 'account' => self::konto($x->account),
            'partner_id' => $x->partner_id, 'partner' => self::partner($x->partner), 'cost_center_id' => $x->cost_center_id, 'cost_center' => $x->costCenter?->name,
            'doc_number' => $x->doc_number, 'match_line_id' => $x->match_line_id, 'purpose' => $x->purpose, 'code' => $x->code,
            'cp_name' => $x->cp_name, 'cp_account' => $x->cp_account, 'reference' => $x->reference,
        ])->all()];
    }

    public function name(Model $m): string
    {
        return "Извод {$m->number}/{$m->year}";
    }

    public function doPreview(BankStatement $s): array
    {
        return Knizi::pregled($this->firm(), Banka::stavki($s));
    }

    public function doPost(BankStatement $s, Request $r): BankStatement
    {
        Banka::post($s, $r->user());

        return $s->fresh();
    }

    public function allImport(Request $r): array
    {
        $raw = $r->validate(['raw' => ['required', 'string', 'max:3000000']], [], ['raw' => 'датотека'])['raw'];
        $o = Banka::uvezi($this->firm(), $r->user(), $raw);

        return $o + ['message' => 'Увезени изводи: '.count($o['created']).($o['skipped'] ? ', прескокнати: '.count($o['skipped']) : '').'.'];
    }
}
