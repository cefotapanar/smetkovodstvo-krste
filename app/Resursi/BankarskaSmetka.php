<?php

namespace App\Resursi;

use App\Models\BankAccount;
use App\Models\User;
use App\Support\Smetka;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class BankarskaSmetka extends Resurs
{
    public string $permission = 'bank';

    public string $model = BankAccount::class;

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
        return ['name' => ['required', 'string', 'max:255'], 'number' => ['required', 'string', 'max:34'], 'bank' => ['nullable', 'string', 'max:255'],
            'currency' => ['required', 'string', 'size:3', 'alpha'], 'account_id' => ['required', 'integer', $this->own('accounts')], 'is_active' => ['nullable', 'boolean']];
    }

    public function attributes(): array
    {
        return ['name' => 'назив', 'number' => 'број на сметка', 'bank' => 'банка', 'currency' => 'валута', 'account_id' => 'конто'];
    }

    public function save(array $data, User $u, ?Model $m): Model
    {
        // Домашна сметка секогаш како 15 цифри — изводот ја носи и како IBAN.
        $data['number'] = Smetka::domashna($data['number']) ?: preg_replace('/\s/', '', $data['number']);
        $data['currency'] = strtoupper($data['currency']);
        if (BankAccount::where('firm_id', $this->firm()->id)->where('number', $data['number'])->when($m, fn ($q) => $q->where('id', '!=', $m->id))->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['number' => 'Сметка со овој број веќе постои.']);
        }

        return parent::save($data, $u, $m);
    }

    public function row(Model $m): array
    {
        return ['id' => $m->id, 'name' => $m->name, 'number' => $m->number, 'bank' => $m->bank, 'currency' => $m->currency, 'account_id' => $m->account_id, 'account' => self::konto($m->account), 'is_active' => (bool) $m->is_active];
    }
}
