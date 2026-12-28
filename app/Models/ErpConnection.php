<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;

/** Врската со „Управник КРСТЕ“ — една по фирма. */
class ErpConnection extends Model
{
    use BelongsToFirm;

    protected $fillable = ['firm_id', 'url', 'token', 'first_sync_at', 'last_sync_at', 'last_error'];

    protected $hidden = ['token'];

    protected $casts = ['token' => 'encrypted', 'first_sync_at' => 'datetime', 'last_sync_at' => 'datetime'];
}
