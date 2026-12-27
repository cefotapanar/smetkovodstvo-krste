<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;

/** Конто на фирмата по вид документ и улога (шема за контирање). */
class PostingAccount extends Model
{
    use BelongsToFirm;

    // Полињата минуваат низ правилата на ресурсот (`App\Resursi`), не од барањето директно.
    protected $guarded = [];

    protected $casts = ['confirmed' => 'boolean'];
}
