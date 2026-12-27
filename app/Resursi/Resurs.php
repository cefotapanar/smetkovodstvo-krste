<?php

namespace App\Resursi;

use App\Models\Firm;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Ресурс = еден вид записи во API-то (`/api/v1/r/<клуч>`): список, еден запис,
 * внес, измена, бришење и дејства. Рутите, дозволите, странирањето, „некој друг
 * го сменил“ (409) и дневникот на дејства се на ЕДНО место (`ResursController`);
 * тука е само она што е различно.
 */
abstract class Resurs
{
    /** Клуч на дозволата; за запишување `<клуч>.write`. */
    public string $permission;

    /** @var class-string<Model> */
    public string $model;

    /** Законски шифрарници немаат фирма. */
    public bool $firmScoped = true;

    public bool $canCreate = true;

    public bool $canDelete = true;

    /** Дејства врз запис: `POST r/<клуч>/{id}/<дејство>` → метод `do<Дејство>`. */
    public array $actions = [];

    /** Дејства без запис: `POST r/<клуч>/-/<дејство>` → метод `all<Дејство>`. */
    public array $collectionActions = [];

    abstract public function rules(Request $r, ?Model $m): array;

    /** @return array<string, mixed> ред во списокот */
    abstract public function row(Model $m): array;

    public function attributes(): array
    {
        return [];
    }

    public function query(Request $r): Builder
    {
        $q = $this->model::query();

        return $this->firmScoped ? $q->where($q->getModel()->getTable().'.firm_id', $this->firm()->id) : $q;
    }

    public function filter(Builder $q, Request $r): Builder
    {
        return $q->orderByDesc('id');
    }

    public function full(Model $m): array
    {
        return $this->row($m);
    }

    /** Списоци за формата и филтрите — се праќаат со секоја страна. */
    public function filters(Request $r): array
    {
        return [];
    }

    public function meta(Builder $q, Request $r): array
    {
        return [];
    }

    public function save(array $data, User $u, ?Model $m): Model
    {
        $m ??= new $this->model($this->firmScoped ? ['firm_id' => $this->firm()->id] : []);
        $m->fill($data)->save();

        return $m;
    }

    public function delete(Model $m): void
    {
        $m->delete();
    }

    /** Како се вика записот — за дневникот и пораките. */
    public function name(Model $m): string
    {
        return (string) ($m->name ?? $m->number ?? $m->id);
    }

    // ── помагала ────────────────────────────────────────────────────────────

    protected function firm(): Firm
    {
        return Firm::current() ?? throw new \LogicException('Ресурс без фирма.');
    }

    protected function own(string $table): \Illuminate\Validation\Rules\Exists
    {
        return Rule::exists($table, 'id')->where('firm_id', $this->firm()->id);
    }

    protected function money(bool $required = false): array
    {
        return [$required ? 'required' : 'nullable', 'numeric', 'between:-9999999999999.99,9999999999999.99', 'decimal:0,2'];
    }

    protected function date(bool $required = false): array
    {
        return [$required ? 'required' : 'nullable', 'date_format:Y-m-d'];
    }

    protected static function konto(?Model $a): ?array
    {
        return $a ? ['id' => $a->id, 'code' => $a->code, 'name' => $a->name] : null;
    }

    protected static function partner(?Model $p): ?array
    {
        return $p ? ['id' => $p->id, 'name' => $p->name, 'tax_id' => $p->tax_id] : null;
    }

    protected static function d(mixed $v): ?string
    {
        return $v === null || $v === '' ? null : substr((string) $v, 0, 10);
    }

    protected static function nalog(Model $m): ?array
    {
        return $m->journal_entry_id && $m->entry ? ['id' => $m->entry->id, 'label' => $m->entry->loadMissing('type')->label()] : null;
    }

    /** Период од филтрите; без нив — цела тековна година (како прегледите во ЕРП-от). */
    protected function period(Builder $q, Request $r, string $kolona = 'date'): Builder
    {
        $r->validate(['from' => $this->date(), 'to' => $this->date()]);

        return $q->when($r->query('from'), fn ($b, $d) => $b->where($kolona, '>=', $d))
            ->when($r->query('to'), fn ($b, $d) => $b->where($kolona, '<=', $d));
    }
}
