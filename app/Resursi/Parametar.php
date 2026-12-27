<?php

namespace App\Resursi;

use App\Models\Parameter;
use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Законски и сопствени параметри по датум. Измена никогаш не ја гази старата
 * вредност за минатото: нова вредност = нов ред со свој датум на важење.
 */
class Parametar extends Resurs
{
    public string $permission = 'setup';

    public string $model = Parameter::class;

    public bool $firmScoped = false;

    public array $actions = ['confirm'];

    public function query(Request $r): Builder
    {
        return parent::query($r)->where(fn ($q) => $q->whereNull('firm_id')->orWhere('firm_id', $this->firm()->id));
    }

    public function filter(Builder $q, Request $r): Builder
    {
        return $q->when($r->query('confirmed') !== null && $r->query('confirmed') !== '', fn ($b) => $b->where('confirmed', $r->query('confirmed') === '1'))
            ->when(trim((string) $r->query('q')), fn ($b, $v) => $b->where(fn ($w) => $w->where('key', 'like', "%$v%")->orWhere('note', 'like', "%$v%")))->orderBy('key')->orderByDesc('valid_from');
    }

    public function filters(Request $r): array
    {
        return ['keys' => $this->query($r)->distinct()->orderBy('key')->pluck('key')->map(fn ($k) => ['key' => $k, 'name' => \App\Moduli\LawData::PARAMETERS_IMINJA[$k] ?? $k])->all()];
    }

    public function rules(Request $r, ?Model $m): array
    {
        return ['key' => ['required', Rule::exists('parameters', 'key')], 'value' => ['required', 'numeric'], 'valid_from' => $this->date(true), 'note' => ['nullable', 'string', 'max:500'], 'confirmed' => ['nullable', 'boolean']];
    }

    public function attributes(): array
    {
        return ['key' => 'параметар', 'value' => 'вредност', 'valid_from' => 'важи од', 'note' => 'белешка'];
    }

    public function save(array $data, User $u, ?Model $m): Model
    {
        // Своја вредност на фирмата; законската ја менува само главен администратор.
        $m ??= new Parameter(['firm_id' => $u->isSuper() ? null : $this->firm()->id]);
        $this->smee($m, $u);
        $m->fill($data + ['updated_by' => $u->id])->save();

        return $m;
    }

    private function smee(Parameter $m, User $u): void
    {
        if ($m->exists && $m->firm_id === null && ! $u->isSuper()) {
            throw new \App\Exceptions\DocumentLocked('Законска вредност ја менува само главен администратор. Додај сопствена вредност за фирмата.');
        }
    }

    public function delete(Model $m): void
    {
        $this->smee($m, request()->user());
        if ($this->model::where('key', $m->key)->count() === 1) {
            throw new \App\Exceptions\DocumentLocked('Последната вредност на параметарот не се брише.');
        }
        $m->delete();
    }

    public function row(Model $m): array
    {
        return ['id' => $m->id, 'own' => $m->firm_id !== null, 'key' => $m->key, 'key_name' => \App\Moduli\LawData::PARAMETERS_IMINJA[$m->key] ?? $m->key, 'value' => is_numeric($m->value) ? (float) $m->value : $m->value, 'valid_from' => self::d($m->valid_from), 'note' => $m->note, 'confirmed' => (bool) $m->confirmed];
    }

    public function name(Model $m): string
    {
        return $m->key;
    }

    public function doConfirm(Parameter $m, Request $r): Parameter
    {
        $m->update(['confirmed' => true, 'updated_by' => $r->user()->id]);

        return $m;
    }
}
