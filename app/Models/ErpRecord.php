<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Еден запис од ЕРП-от, како што го понудил последен пат (`App\Moduli\Krste`). */
class ErpRecord extends Model
{
    use BelongsToFirm;

    protected $guarded = [];

    protected $casts = ['data' => 'array', 'imported_data' => 'array', 'offered' => 'boolean', 'gone' => 'boolean', 'imported_at' => 'datetime', 'skipped_at' => 'datetime'];

    public const SOSTOJBI = ['new' => 'Нови', 'changed' => 'Сменети', 'rest' => 'Без документи', 'skipped' => 'Прескокнати', 'imported' => 'Преземени'];

    public function scopeVoSostojba(Builder $q, string $s): Builder
    {
        return match ($s) {
            'new'      => $q->whereNull('local_id')->whereNull('skipped_at')->where('gone', false)->where('offered', true),
            'rest'     => $q->whereNull('local_id')->whereNull('skipped_at')->where('gone', false)->where('offered', false),
            'skipped'  => $q->whereNull('local_id')->whereNotNull('skipped_at')->where('gone', false),
            'changed'  => $q->whereNotNull('local_id')->where('gone', false)->where(fn ($w) => $w->whereNull('imported_hash')->orWhereColumn('imported_hash', '!=', 'hash')),
            'imported' => $q->whereNotNull('local_id')->where(fn ($w) => $w->where('gone', true)->orWhereColumn('imported_hash', 'hash')),
        };
    }
}
