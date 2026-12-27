<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payroll extends Model
{
    use BelongsToFirm;

    // Полињата минуваат низ правилата на ресурсот (`App\Resursi`), не од барањето директно.
    protected $guarded = [];

    protected $casts = ['params' => 'array'];

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function rows(): HasMany
    {
        return $this->hasMany(PayrollItem::class)->orderBy('id');
    }
}
