<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;

class Partner extends Model
{
    use BelongsToFirm;

    protected $fillable = ['firm_id', 'name', 'full_name', 'tax_id', 'address', 'city', 'country', 'erp_customer_id', 'is_active',
        'email', 'phone', 'contact', 'payment_days', 'is_person', 'is_related'];

    protected $casts = ['is_active' => 'boolean', 'is_person' => 'boolean', 'is_related' => 'boolean', 'erp_customer_id' => 'integer'];

    public function isUsed(): bool
    {
        return JournalLine::where('partner_id', $this->id)->exists() || Document::where('partner_id', $this->id)->exists();
    }
}
