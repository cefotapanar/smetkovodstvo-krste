<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;

/** Вредност со датум на важење. `firm_id` NULL = законска, за сите. */
class Parameter extends Model
{
    use BelongsToFirm;

    // Полињата минуваат низ правилата на ресурсот (`App\Resursi`), не од барањето директно.
    protected $guarded = [];

    protected $casts = ['confirmed' => 'boolean'];
}
