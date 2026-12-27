<?php

namespace App\Resursi;

use App\Exceptions\DocumentLocked;
use App\Models\Payroll;
use App\Models\User;
use App\Moduli\Knizi;
use App\Moduli\Plati;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class Plata extends Resurs
{
    public string $permission = 'payroll';

    public string $model = Payroll::class;

    public array $actions = ['preview', 'post', 'preview-mpin'];

    public function query(Request $r): Builder
    {
        return parent::query($r)->with('entry.type');
    }

    public function filter(Builder $q, Request $r): Builder
    {
        return $q->when($r->query('year'), fn ($b, $v) => $b->where('year', (int) $v))->orderByDesc('year')->orderByDesc('month');
    }

    public function rules(Request $r, ?Model $m): array
    {
        $cas = ['nullable', 'numeric', 'between:0,400'];

        return ['year' => ['required', 'integer', 'between:2020,2100'], 'month' => ['required', 'integer', 'between:1,12'], 'date' => $this->date(), 'pay_date' => $this->date(), 'hours' => ['nullable', 'integer', 'between:1,250'],
            'rows' => ['nullable', 'array', 'max:500'], 'rows.*.employee_id' => ['required', 'integer', $this->own('employees')], 'rows.*.hours_work' => $cas, 'rows.*.hours_vacation' => $cas, 'rows.*.hours_sick' => $cas, 'rows.*.hours_overtime' => $cas,
            'rows.*.hours_unpaid' => $cas, 'rows.*.sick_percent' => ['nullable', 'numeric', 'between:0,100'], 'rows.*.bonus' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'], 'rows.*.deductions' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'], 'rows.*.deduction_note' => ['nullable', 'string', 'max:255']];
    }

    public function attributes(): array
    {
        return ['year' => 'година', 'month' => 'месец', 'date' => 'датум на книжење', 'pay_date' => 'датум на исплата', 'hours' => 'фонд на часови', 'rows.*.bonus' => 'додаток', 'rows.*.deductions' => 'одбивки'];
    }

    public function save(array $data, User $u, ?Model $m): Model
    {
        return Plati::save($this->firm(), $u, $data, $m);
    }

    public function delete(Model $m): void
    {
        if ($m->status !== 'new') {
            throw new DocumentLocked('Прокнижена плата не се брише — сторнирај го налогот.');
        }
        $m->delete();
    }

    public function row(Model $m): array
    {
        return ['id' => $m->id, 'year' => $m->year, 'month' => $m->month, 'label' => sprintf('%02d/%d', $m->month, $m->year), 'date' => self::d($m->date), 'pay_date' => self::d($m->pay_date), 'hours' => $m->hours, 'gross' => (float) $m->gross,
            'contributions' => (float) $m->contributions, 'tax' => (float) $m->tax, 'net' => (float) $m->net, 'status' => $m->status, 'status_label' => $m->status === 'posted' ? 'Прокнижена' : 'Непрокнижена', 'entry' => self::nalog($m)];
    }

    public function full(Model $m): array
    {
        $broj = ['hours_work', 'hours_vacation', 'hours_sick', 'sick_percent', 'hours_overtime', 'hours_unpaid', 'bonus', 'gross', 'base', 'pio', 'health', 'health_extra', 'unemployment', 'top_up', 'allowance', 'tax_base', 'tax', 'net', 'deductions', 'payable'];

        return $this->row($m) + ['params' => $m->params, 'rows' => $m->rows()->with('employee')->get()->sortBy('employee.name')->values()->map(fn ($i) => ['employee_id' => $i->employee_id, 'employee' => $i->employee->name, 'deduction_note' => $i->deduction_note]
            + array_map('floatval', $i->only($broj)))->all()];
    }

    public function name(Model $m): string
    {
        return sprintf('Плата %02d/%d', $m->month, $m->year);
    }

    public function doPreview(Payroll $m): array
    {
        return Knizi::pregled($this->firm(), Plati::stavki($m));
    }

    public function doPost(Payroll $m, Request $r): Payroll
    {
        Plati::knizi($m, $r->user());

        return $m->fresh();
    }

    public function doPreviewMpin(Payroll $m): array
    {
        return ['name' => sprintf('MPIN_%d_%02d.xml', $m->year, $m->month), 'content' => Plati::mpin($m, $this->firm())];
    }
}
