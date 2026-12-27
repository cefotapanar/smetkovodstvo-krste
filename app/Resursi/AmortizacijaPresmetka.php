<?php

namespace App\Resursi;

use App\Exceptions\DocumentLocked;
use App\Models\DepreciationRun;
use App\Models\User;
use App\Moduli\Amortizacija;
use App\Moduli\Knizi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class AmortizacijaPresmetka extends Resurs
{
    public string $permission = 'fixed_assets';

    public string $model = DepreciationRun::class;

    public array $actions = ['preview', 'post'];

    public function query(Request $r): Builder
    {
        return parent::query($r)->with('entry.type');
    }

    public function filter(Builder $q, Request $r): Builder
    {
        return $q->orderByDesc('date_to')->orderByDesc('id');
    }

    public function rules(Request $r, ?Model $m): array
    {
        return ['date_from' => $this->date(true), 'date_to' => $this->date(true)];
    }

    public function attributes(): array
    {
        return ['date_from' => 'од', 'date_to' => 'до'];
    }

    public function save(array $data, User $u, ?Model $m): Model
    {
        if ($m) {
            throw new DocumentLocked('Пресметката не се менува — избриши ја и направи нова.');
        }

        return Amortizacija::presmetaj($this->firm(), $u, $data['date_from'], $data['date_to']);
    }

    public function delete(Model $m): void
    {
        if ($m->status !== 'new') {
            throw new DocumentLocked('Прокнижено не се брише — сторнирај го налогот.');
        }
        $m->delete();
    }

    public function row(Model $m): array
    {
        return ['id' => $m->id, 'date_from' => self::d($m->date_from), 'date_to' => self::d($m->date_to), 'total' => (float) $m->total, 'tax_total' => (float) $m->tax_total, 'status' => $m->status,
            'status_label' => ['new' => 'Непрокнижена', 'posted' => 'Прокнижена', 'disposal' => 'При отуѓување'][$m->status] ?? $m->status, 'entry' => self::nalog($m)];
    }

    public function full(Model $m): array
    {
        return $this->row($m) + ['rows' => $m->rows()->with('asset')->get()->map(fn ($l) => ['inv_no' => $l->asset->inv_no, 'name' => $l->asset->name, 'days' => $l->days, 'rate' => (float) $l->rate, 'amount' => (float) $l->amount, 'tax_amount' => (float) $l->tax_amount])->all()];
    }

    public function name(Model $m): string
    {
        return 'Амортизација до '.self::d($m->date_to);
    }

    public function doPreview(DepreciationRun $m): array
    {
        return Knizi::pregled($this->firm(), Amortizacija::stavki($m));
    }

    public function doPost(DepreciationRun $m, Request $r): DepreciationRun
    {
        Amortizacija::knizi($m, $r->user());

        return $m->fresh();
    }
}
