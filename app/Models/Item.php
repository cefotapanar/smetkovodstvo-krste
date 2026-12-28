<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;

/** Артикл — само шифрарник. Количините и набавните цени остануваат во ЕРП-от. */
class Item extends Model
{
    use BelongsToFirm;

    public const KINDS = ['goods' => 'Стока', 'product' => 'Производ', 'service' => 'Услуга'];

    protected $fillable = ['firm_id', 'code', 'name', 'unit', 'vat_rate', 'kind', 'category', 'barcode', 'erp_item_id', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];
}
