<?php

namespace App\Resursi;

use App\Exceptions\DocumentLocked;
use App\Models\Account;
use App\Models\DepreciationGroup;
use App\Models\DepreciationLine;
use App\Models\FixedAsset;
use App\Models\User;
use App\Moduli\Amortizacija;
use App\Support\Money;
use Illuminate\Validation\Rule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Основни средства и ситен инвентар — иста картотека, `kind` ги дели. */
class Sredstvo extends Resurs
{
    public string $permission = 'fixed_assets';

    public string $model = FixedAsset::class;

    public array $actions = ['dispose'];

    public function __construct(private string $vid)
    {
    }

    public function query(Request $r): Builder
    {
        return parent::query($r)->where('kind', $this->vid)->with(['account', 'accAccount', 'expenseAccount', 'group', 'costCenter', 'partner', 'entry.type']);
    }

    public function filter(Builder $q, Request $r): Builder
    {
        return $q->when($r->query('status'), fn ($b, $v) => $b->where('status', $v))->when($r->query('account_id'), fn ($b, $v) => $b->where('account_id', (int) $v))
            ->when(trim((string) $r->query('q')), fn ($b, $v) => $b->where(fn ($w) => $w->where('name', 'like', "%$v%")->orWhere('inv_no', 'like', "%$v%")->orWhere('serial_no', 'like', "%$v%")->orWhere('person', 'like', "%$v%")))->orderBy('inv_no');
    }

    public function filters(Request $r): array
    {
        return ['groups' => $this->vid === 'asset' ? DepreciationGroup::orderBy('code')->get()->map(fn ($g) => ['id' => $g->id, 'code' => $g->code, 'name' => $g->name, 'rate' => (float) $g->rate])->all() : [],
            'next_no' => $this->sleden()];
    }

    private function sleden(): string
    {
        $p = $this->vid === 'small' ? 'СИ-' : '';
        $max = FixedAsset::where('firm_id', $this->firm()->id)->where('kind', $this->vid)->pluck('inv_no')->map(fn ($x) => (int) preg_replace('/\D/', '', $x))->max() ?? 0;

        return $p.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    public function rules(Request $r, ?Model $m): array
    {
        $a = $this->vid === 'asset';

        return ['inv_no' => ['required', 'string', 'max:30', Rule::unique('fixed_assets', 'inv_no')->where('firm_id', $this->firm()->id)->ignore($m?->id)], 'name' => ['required', 'string', 'max:255'],
            'depreciation_group_id' => ['nullable', 'integer', Rule::exists('depreciation_groups', 'id')], 'account_id' => ['required', 'integer', $this->own('accounts')],
            'acc_account_id' => ['nullable', 'integer', $this->own('accounts')], 'expense_account_id' => ['nullable', 'integer', $this->own('accounts')], 'cost_center_id' => ['nullable', 'integer', $this->own('cost_centers')],
            'partner_id' => ['nullable', 'integer', $this->own('partners')], 'doc_number' => ['nullable', 'string', 'max:50'], 'acquired_at' => $this->date(true), 'in_use_from' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:acquired_at'],
            'cost' => ['required', 'numeric', 'gt:0', 'decimal:0,2'], 'residual' => ['nullable', 'numeric', 'min:0', 'lt:cost', 'decimal:0,2'], 'rate' => [$a ? 'required' : 'nullable', 'numeric', 'between:0,100'],
            'tax_rate' => ['nullable', 'numeric', 'between:0,100'], 'opening_date' => $this->date(), 'opening_accumulated' => ['nullable', 'numeric', 'min:0', 'lte:cost', 'decimal:0,2'], 'opening_tax_accumulated' => ['nullable', 'numeric', 'min:0', 'lte:cost', 'decimal:0,2'],
            'location' => ['nullable', 'string', 'max:255'], 'person' => ['nullable', 'string', 'max:255'], 'serial_no' => ['nullable', 'string', 'max:80'], 'note' => ['nullable', 'string', 'max:500']];
    }

    public function attributes(): array
    {
        return ['inv_no' => 'инвентарен број', 'name' => 'назив', 'account_id' => 'конто', 'acquired_at' => 'датум на набавка', 'in_use_from' => 'датум на употреба', 'cost' => 'набавна вредност', 'residual' => 'остаток на вредност',
            'rate' => 'стапка', 'tax_rate' => 'даночна стапка', 'opening_accumulated' => 'преземена исправка', 'opening_tax_accumulated' => 'преземена даночна амортизација', 'opening_date' => 'датум на преземање'];
    }

    public function save(array $data, User $u, ?Model $m): Model
    {
        if ($m && $m->status !== 'active') {
            throw new DocumentLocked('Средството е отуѓено — прво сторнирај го налогот за отуѓување.');
        }
        // Од овие броеви е веќе пресметана амортизација: промена би ја разидела картотеката од книгите.
        if ($m && DepreciationLine::where('fixed_asset_id', $m->id)->exists()) {
            foreach (['cost', 'in_use_from', 'opening_date', 'opening_accumulated', 'opening_tax_accumulated', 'account_id', 'acc_account_id'] as $k) {
                $novo = $data[$k] ?? null;
                $staro = $m->{$k};
                $isto = in_array($k, ['cost', 'opening_accumulated', 'opening_tax_accumulated'], true) ? Money::cents($novo ?? 0) === Money::cents($staro ?? 0) : (string) substr((string) $novo, 0, 10) === (string) substr((string) $staro, 0, 10);
                if (! $isto) {
                    throw new DocumentLocked('За средството веќе има амортизација — „'.($this->attributes()[$k] ?? $k).'“ не се менува. Прво врати ги пресметките.');
                }
            }
        }
        if (! empty($data['opening_accumulated']) && empty($data['opening_date'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['opening_date' => 'Внеси до кој датум е преземената исправка.']);
        }
        $data['tax_rate'] ??= (! empty($data['depreciation_group_id']) ? DepreciationGroup::find($data['depreciation_group_id'])->rate : ($data['rate'] ?? 0));
        foreach (['residual', 'rate', 'opening_accumulated', 'opening_tax_accumulated'] as $k) {
            $data[$k] ??= 0;
        }

        return parent::save(['kind' => $this->vid] + $data, $u, $m);
    }

    public function delete(Model $m): void
    {
        if ($m->status !== 'active' || DepreciationLine::where('fixed_asset_id', $m->id)->exists()) {
            throw new DocumentLocked('Средството има пресметки — не се брише, туку се отуѓува.');
        }
        $m->delete();
    }

    public function row(Model $m): array
    {
        [$d] = Amortizacija::dosega($m);

        return ['id' => $m->id, 'account' => self::konto($m->account), 'acc_account' => self::konto($m->accAccount), 'expense_account' => self::konto($m->expenseAccount), 'group' => $m->group ? ['id' => $m->group->id, 'code' => $m->group->code, 'name' => $m->group->name] : null,
            'cost_center' => $m->costCenter?->name, 'partner' => self::partner($m->partner), 'acquired_at' => self::d($m->acquired_at), 'in_use_from' => self::d($m->in_use_from), 'opening_date' => self::d($m->opening_date), 'disposed_at' => self::d($m->disposed_at),
            'cost' => (float) $m->cost, 'residual' => (float) $m->residual, 'rate' => (float) $m->rate, 'tax_rate' => (float) $m->tax_rate, 'opening_accumulated' => (float) $m->opening_accumulated, 'opening_tax_accumulated' => (float) $m->opening_tax_accumulated,
            'accumulated' => Money::out($d), 'book_value' => Money::out(Money::cents($m->cost) - $d), 'status_label' => $m->status === 'active' ? 'Активно' : 'Отуѓено', 'entry' => self::nalog($m)]
            + $m->only(['inv_no', 'name', 'depreciation_group_id', 'account_id', 'acc_account_id', 'expense_account_id', 'cost_center_id', 'partner_id', 'doc_number', 'location', 'person', 'serial_no', 'note', 'status', 'disposal_kind']);
    }

    public function name(Model $m): string
    {
        return $m->inv_no.' '.$m->name;
    }

    public function doDispose(FixedAsset $a, Request $r): FixedAsset
    {
        $d = $r->validate(['date' => $this->date(true), 'kind' => ['required', Rule::in(['sale', 'scrap', 'shortage'])], 'amount' => $this->money()], [], ['date' => 'датум', 'kind' => 'вид']);
        Amortizacija::otugji($a, $r->user(), $d['date'], $d['kind'], isset($d['amount']) ? (string) $d['amount'] : null);

        return $a->fresh();
    }
}
