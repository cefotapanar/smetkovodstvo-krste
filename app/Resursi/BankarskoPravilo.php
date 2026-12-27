<?php

namespace App\Resursi;

use App\Models\BankRule;
use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class BankarskoPravilo extends Resurs
{
    public string $permission = 'bank';

    public string $model = BankRule::class;

    public const POLINJA = ['purpose' => 'Опис', 'name' => 'Назив на страната', 'code' => 'Шифра на плаќање', 'account' => 'Сметка на страната'];

    public function query(Request $r): Builder
    {
        return parent::query($r)->with(['account', 'partner']);
    }

    public function filter(Builder $q, Request $r): Builder
    {
        return $q->orderBy('sort')->orderBy('id');
    }

    public function rules(Request $r, ?Model $m): array
    {
        return ['direction' => ['nullable', Rule::in(['in', 'out'])], 'field' => ['required', Rule::in(array_keys(self::POLINJA))], 'contains' => ['required', 'string', 'max:100'],
            'account_id' => ['required', 'integer', $this->own('accounts')], 'partner_id' => ['nullable', 'integer', $this->own('partners')], 'sort' => ['nullable', 'integer', 'between:0,65000']];
    }

    public function attributes(): array
    {
        return ['field' => 'поле', 'contains' => 'содржи', 'account_id' => 'конто', 'sort' => 'редослед'];
    }

    public function save(array $data, User $u, ?Model $m): Model
    {
        $data['sort'] ??= $m->sort ?? 100;

        return parent::save($data, $u, $m);
    }

    public function row(Model $m): array
    {
        return ['id' => $m->id, 'direction' => $m->direction, 'field' => $m->field, 'field_label' => self::POLINJA[$m->field] ?? $m->field, 'contains' => $m->contains, 'account_id' => $m->account_id,
            'account' => self::konto($m->account), 'partner_id' => $m->partner_id, 'partner' => self::partner($m->partner), 'sort' => $m->sort];
    }

    public function name(Model $m): string
    {
        return $m->contains;
    }
}
