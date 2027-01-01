<?php

namespace App\Resursi;

use App\Models\CashDesk;
use App\Moduli\Blagajna;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class Blagajni extends Resurs
{
    public string $permission = 'cash';

    public string $model = CashDesk::class;

    public function query(Request $r): Builder
    {
        return parent::query($r)->with('account');
    }

    public function filter(Builder $q, Request $r): Builder
    {
        return $q->orderBy('name');
    }

    public function rules(Request $r, ?Model $m): array
    {
        return ['name' => ['required', 'string', 'max:255'], 'account_id' => ['required', 'integer', $this->own('accounts')], 'cash_limit' => $this->money(), 'is_active' => ['nullable', 'boolean']];
    }

    public function attributes(): array
    {
        return ['name' => 'назив', 'account_id' => 'конто', 'cash_limit' => 'благајнички максимум'];
    }

    public function row(Model $m): array
    {
        return ['id' => $m->id, 'name' => $m->name, 'account_id' => $m->account_id, 'account' => self::konto($m->account), 'cash_limit' => $m->cash_limit === null ? null : (float) $m->cash_limit,
            'balance' => Money::out(Blagajna::sostojba($m, now()->toDateString())), 'is_active' => (bool) $m->is_active];
    }
}
