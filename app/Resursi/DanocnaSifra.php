<?php

namespace App\Resursi;

use App\Models\TaxCode;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class DanocnaSifra extends Resurs
{
    public string $permission = 'setup';

    public string $model = TaxCode::class;

    public bool $firmScoped = false;

    // Шифрите се врзани за полињата во ДДВ-04 — нова доаѓа со измена на законот, преку верзија.
    public bool $canCreate = false;

    public bool $canDelete = false;

    public function filter(Builder $q, Request $r): Builder
    {
        return $q->orderBy('sort');
    }

    public function rules(Request $r, ?Model $m): array
    {
        return ['name' => ['required', 'string', 'max:255'], 'is_active' => ['nullable', 'boolean']];
    }

    public function attributes(): array
    {
        return ['name' => 'назив'];
    }

    public function save(array $data, User $u, ?Model $m): Model
    {
        // Заедничка е за сите фирми.
        abort_unless($u->isSuper(), 403, 'Даночните шифри ги менува само главен администратор.');

        return parent::save($data, $u, $m);
    }

    public function row(Model $m): array
    {
        return ['id' => $m->id, 'direction_label' => ['out' => 'Излезен промет', 'in' => 'Влезен промет', 'rev' => 'Обратно задолжување'][$m->direction], 'rate' => (float) $m->rate, 'deductible' => (bool) $m->deductible, 'is_active' => (bool) $m->is_active,
            'fields' => implode(', ', array_filter([$m->out_base, $m->out_vat, $m->in_base, $m->in_vat]))] + $m->only(['code', 'name', 'direction']);
    }
}
