<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use App\Models\Concerns\ImaPrebaruvanje;
use App\Support\Transliterator;
use Illuminate\Database\Eloquent\Model;

class Partner extends Model
{
    use BelongsToFirm;
    use ImaPrebaruvanje;

    protected $fillable = ['firm_id', 'name', 'full_name', 'tax_id', 'address', 'city', 'country', 'erp_customer_id', 'is_active',
        'email', 'phone', 'contact', 'payment_days', 'is_person', 'is_related'];

    protected $hidden = ['search'];

    protected $casts = ['is_active' => 'boolean', 'is_person' => 'boolean', 'is_related' => 'boolean', 'erp_customer_id' => 'integer'];

    public function isUsed(): bool
    {
        return JournalLine::where('partner_id', $this->id)->exists() || Document::where('partner_id', $this->id)->exists();
    }

    public function zaPrebaruvanje(): string
    {
        return Transliterator::kolona($this->name, $this->tax_id, $this->phone);
    }
}
