<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use App\Models\Concerns\ImaPrebaruvanje;
use App\Support\Transliterator;
use Illuminate\Database\Eloquent\Model;

/** Артикл — само шифрарник. Количините и набавните цени остануваат во ЕРП-от. */
class Item extends Model
{
    use BelongsToFirm;
    use ImaPrebaruvanje;

    public const KINDS = ['goods' => 'Стока', 'product' => 'Производ', 'service' => 'Услуга'];

    protected $fillable = ['firm_id', 'code', 'name', 'unit', 'vat_rate', 'kind', 'category', 'barcode', 'erp_item_id', 'is_active'];

    protected $hidden = ['search'];

    protected $casts = ['is_active' => 'boolean'];

    public function zaPrebaruvanje(): string
    {
        return Transliterator::kolona($this->name, $this->code, $this->barcode);
    }
}
