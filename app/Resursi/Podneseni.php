<?php

namespace App\Resursi;

use App\Models\Filing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class Podneseni extends Resurs
{
    public string $permission = 'vat';

    public string $model = Filing::class;

    public bool $canCreate = false;

    public bool $canDelete = false;

    public function query(Request $r): Builder
    {
        return parent::query($r)->with(['entry.type', 'creator']);
    }

    public function filter(Builder $q, Request $r): Builder
    {
        return $q->when($r->query('form'), fn ($b, $v) => $b->where('form', $v))->when($r->query('year'), fn ($b, $v) => $b->where('year', (int) $v))->orderByDesc('year')->orderByDesc('period')->orderByDesc('version');
    }

    public function rules(Request $r, ?Model $m): array
    {
        return ['note' => ['nullable', 'string', 'max:255']];
    }

    public function row(Model $m): array
    {
        return ['id' => $m->id, 'form' => $m->form, 'form_label' => ['ddv04' => 'ДДВ-04', 'db' => 'ДБ', 'dbvp' => 'ДБ-ВП', 'bs' => 'Биланс на состојба', 'bu' => 'Биланс на успех', 'de' => 'ДЕ'][$m->form] ?? $m->form, 'year' => $m->year, 'period' => $m->period, 'version' => $m->version,
            'note' => $m->note, 'status' => $m->status, 'status_label' => $m->status === 'posted' ? 'Поднесена' : 'Сторнирана', 'app_version' => $m->app_version, 'created_by' => $m->creator?->name, 'created_at' => $m->created_at?->format('Y-m-d H:i'), 'entry' => self::nalog($m)];
    }

    public function full(Model $m): array
    {
        return $this->row($m) + ['form_data' => $m->data];
    }

    public function name(Model $m): string
    {
        return $m->form.' '.($m->period ?: $m->year);
    }
}
