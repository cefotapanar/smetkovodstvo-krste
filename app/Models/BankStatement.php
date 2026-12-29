<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BankStatement extends Model
{
    use BelongsToFirm;

    // Полињата минуваат низ правилата на ресурсот (`App\Resursi`), не од барањето директно.
    protected $guarded = [];

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function original(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(BankStatementFile::class);
    }

    public function rows(): HasMany
    {
        return $this->hasMany(BankStatementLine::class)->orderBy('line_no');
    }
}
