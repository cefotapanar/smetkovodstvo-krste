<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VatEntry extends Model
{
    use BelongsToFirm;

    // Полињата минуваат низ правилата на ресурсот (`App\Resursi`), не од барањето директно.
    protected $guarded = [];

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function taxCode(): BelongsTo
    {
        return $this->belongsTo(TaxCode::class, 'tax_code_id');
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /** ДДВ записот е дел од налогот — прокнижен не се менува (како ставката). */
    protected static function booted(): void
    {
        $guard = function (self $v) {
            if (JournalEntry::whereKey($v->journal_entry_id)->where('status', JournalEntry::POSTED)->exists()) {
                throw new \App\Exceptions\DocumentLocked('ДДВ запис на прокнижен налог не се менува — само сторно.');
            }
        };
        static::creating($guard);
        static::updating($guard);
        static::deleting($guard);
    }
}
