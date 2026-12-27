<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PartnerAccount extends Model
{
    use BelongsToFirm;

    // Полињата минуваат низ правилата на ресурсот (`App\Resursi`), не од барањето директно.
    protected $guarded = [];

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }
}
