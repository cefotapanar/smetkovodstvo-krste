<?php

namespace App\Resursi;

use App\Models\Employee;
use App\Models\User;
use App\Support\Transliterator;
use Illuminate\Validation\Rule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class Vraboten extends Resurs
{
    public string $permission = 'payroll';

    public string $model = Employee::class;

    public function query(Request $r): Builder
    {
        return parent::query($r)->with('costCenter');
    }

    public function filter(Builder $q, Request $r): Builder
    {
        return $q->when($r->query('status') === 'active', fn ($b) => $b->where('is_active', true))->when(trim((string) $r->query('q')), fn ($b, $v) => $b->where(fn ($w) => Transliterator::bara($w, $v, ['name'])->orWhere('embg', 'like', "$v%")))->orderBy('name');
    }

    public function rules(Request $r, ?Model $m): array
    {
        return ['name' => ['required', 'string', 'max:255'], 'embg' => ['required', 'regex:/^\d{13}$/', Rule::unique('employees', 'embg')->where('firm_id', $this->firm()->id)->ignore($m?->id)], 'address' => ['nullable', 'string', 'max:255'],
            'municipality' => ['nullable', 'string', 'max:5'], 'bank_account' => ['nullable', 'string', 'max:34'], 'bank' => ['nullable', 'string', 'max:255'], 'position' => ['nullable', 'string', 'max:255'], 'hired_at' => $this->date(true),
            'left_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:hired_at'], 'contract_no' => ['nullable', 'string', 'max:40'], 'gross' => ['required', 'numeric', 'gt:0', 'decimal:0,2'], 'weekly_hours' => ['nullable', 'numeric', 'between:1,40'],
            'allowance' => ['nullable', 'boolean'], 'prior_months' => ['nullable', 'integer', 'between:0,600'], 'seniority' => ['nullable', 'boolean'], 'production' => ['nullable', 'boolean'], 'mpin_codes' => ['nullable', 'string', 'max:200'],
            'cost_center_id' => ['nullable', 'integer', $this->own('cost_centers')], 'is_active' => ['nullable', 'boolean']];
    }

    public function attributes(): array
    {
        return ['name' => 'име', 'embg' => 'ЕМБГ', 'hired_at' => 'датум на вработување', 'left_at' => 'датум на престанок', 'gross' => 'бруто плата', 'weekly_hours' => 'часови неделно', 'prior_months' => 'претходен стаж', 'municipality' => 'шифра на општина', 'address' => 'адреса', 'bank_account' => 'трансакциска сметка', 'bank' => 'банка', 'position' => 'работно место',
            'contract_no' => 'број на договор', 'mpin_codes' => 'шифри за МПИН', 'allowance' => 'лично ослободување', 'seniority' => 'минат труд', 'production' => 'производство', 'is_active' => 'активен', 'cost_center_id' => 'место на трошок'];
    }

    public function save(array $data, User $u, ?Model $m): Model
    {
        // Празно поле не смее да го прегази почетното од базата (колоните не примаат NULL).
        foreach (['weekly_hours' => 40, 'prior_months' => 0] as $k => $zad) {
            if (array_key_exists($k, $data) && $data[$k] === null) {
                $data[$k] = $zad;
            }
        }

        return parent::save($data, $u, $m);
    }

    public function row(Model $m): array
    {
        return ['id' => $m->id, 'hired_at' => self::d($m->hired_at), 'left_at' => self::d($m->left_at), 'gross' => (float) $m->gross, 'weekly_hours' => (float) $m->weekly_hours, 'allowance' => (bool) $m->allowance, 'seniority' => (bool) $m->seniority,
            'production' => (bool) $m->production, 'is_active' => (bool) $m->is_active, 'cost_center' => $m->costCenter?->name] + $m->only(['name', 'embg', 'address', 'municipality', 'bank_account', 'bank', 'position', 'contract_no', 'prior_months', 'mpin_codes', 'cost_center_id']);
    }
}
