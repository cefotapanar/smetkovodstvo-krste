<?php

namespace App\Models\Concerns;

use App\Support\Transliterator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Пребарување без разлика на писмо, во двете насоки: „Alkaloid“ ↔ „Алкалоид“.
 * Моделот кажува од што се гради колоната `search` (`zaPrebaruvanje`).
 *
 * ⚠ `insert()` и масовен `update()` не минуваат низ моделот — таму `search` се
 * пишува изречно, инаку записот постои а не се наоѓа.
 */
trait ImaPrebaruvanje
{
    abstract public function zaPrebaruvanje(): string;

    protected static function bootImaPrebaruvanje(): void
    {
        // ⚠ Без вратена вредност: `saving` запира на првиот слушател што враќа нешто, па другите не би се извршиле.
        static::saving(function ($m): void {
            $m->search = $m->zaPrebaruvanje();
        });
    }

    public function scopeBaraj(Builder $q, ?string $baranje): Builder
    {
        $n = Transliterator::normalize($baranje);

        return $n === '' ? $q : $q->where($this->getTable().'.search', 'like', "%$n%");
    }
}
