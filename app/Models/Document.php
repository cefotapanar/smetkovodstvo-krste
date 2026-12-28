<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Документ за контирање — рачен или од ЕРП-от, ист облик. */
class Document extends Model
{
    use BelongsToFirm;

    // Полињата минуваат низ правилата на ресурсот (`App\Resursi`), не од барањето директно.
    protected $guarded = [];

    protected $casts = ['partner_data' => 'array', 'data' => 'array', 'checked_at' => 'datetime'];

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Записот од Крсте. ⚠ `local_id` кај клиент и артикл е друг број — затоа само видовите документи. */
    public function erpRecord(): HasOne
    {
        return $this->hasOne(ErpRecord::class, 'local_id')->whereIn('kind', \App\Moduli\Krste::vidovi(true));
    }

    public function rows(): HasMany
    {
        return $this->hasMany(DocumentRow::class)->orderBy('row_no');
    }
}
