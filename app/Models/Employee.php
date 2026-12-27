<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Employee extends Model
{
    use BelongsToFirm;

    // Полињата минуваат низ правилата на ресурсот (`App\Resursi`), не од барањето директно.
    protected $guarded = [];

    protected $casts = ['allowance' => 'boolean', 'seniority' => 'boolean', 'production' => 'boolean', 'is_active' => 'boolean'];

    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class, 'cost_center_id');
    }
}
