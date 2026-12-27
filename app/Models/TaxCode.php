<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;

/** Даночна шифра: стапка и полиња во ДДВ-04. */
class TaxCode extends Model
{
    use BelongsToFirm;

    // Полињата минуваат низ правилата на ресурсот (`App\Resursi`), не од барањето директно.
    protected $guarded = [];

    protected $casts = ['deductible' => 'boolean', 'is_active' => 'boolean'];
}
