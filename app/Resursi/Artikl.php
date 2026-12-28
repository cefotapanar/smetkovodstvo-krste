<?php

namespace App\Resursi;

use App\Models\Item;
use App\Moduli\Krste;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Артикли — шифрарник преземен од ЕРП-от; без количини и цени (тие се таму). */
class Artikl extends Resurs
{
    // Иста дозвола со клиентите: нов клуч во каталогот би го немал никој додека не му се додели.
    public string $permission = 'partners';

    public string $model = Item::class;

    public function filter(Builder $q, Request $r): Builder
    {
        return $q->when($r->query('kind'), fn ($b, $v) => $b->where('kind', $v))
            ->when(trim((string) $r->query('q')), fn ($b, $v) => $b->where(fn ($w) => $w->where('name', 'like', "%$v%")->orWhere('code', 'like', "%$v%")->orWhere('barcode', $v)))
            ->orderBy('name')->orderBy('id');
    }

    public function rules(Request $r, ?Model $m): array
    {
        return ['code' => ['required', 'string', 'max:60', Rule::unique('items', 'code')->where('firm_id', $this->firm()->id)->ignore($m?->id)], 'name' => ['required', 'string', 'max:255'],
            'unit' => ['nullable', 'string', 'max:20'], 'vat_rate' => ['required', 'numeric', 'between:0,100', 'decimal:0,2'], 'kind' => ['required', Rule::in(array_keys(Item::KINDS))],
            'category' => ['nullable', 'string', 'max:255'], 'barcode' => ['nullable', 'string', 'max:60'], 'is_active' => ['nullable', 'boolean']];
    }

    public function attributes(): array
    {
        return ['code' => 'шифра', 'name' => 'назив', 'unit' => 'мерка', 'vat_rate' => 'ДДВ', 'kind' => 'вид', 'category' => 'категорија', 'barcode' => 'баркод', 'is_active' => 'активен'];
    }

    public function delete(Model $m): void
    {
        Krste::izbrishan($this->firm(), 'item', $m->id);
        $m->delete();
    }

    public function filters(Request $r): array
    {
        return ['kinds' => Item::KINDS];
    }

    public function row(Model $m): array
    {
        return ['id' => $m->id, 'vat_rate' => (float) $m->vat_rate, 'is_active' => (bool) $m->is_active] + $m->only(['code', 'name', 'unit', 'kind', 'category', 'barcode', 'erp_item_id']);
    }
}
