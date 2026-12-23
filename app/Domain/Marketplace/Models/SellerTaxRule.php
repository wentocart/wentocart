<?php

namespace App\Domain\Marketplace\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'seller_id',
    'name',
    'country_code',
    'region_code',
    'rate',
    'tax_class_id',
    'vat_registration',
    'is_compound',
    'is_enabled',
    'priority',
])]
class SellerTaxRule extends Model
{
    protected function casts(): array
    {
        return [
            'rate' => 'decimal:4',
            'is_compound' => 'boolean',
            'is_enabled' => 'boolean',
            'priority' => 'integer',
        ];
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class);
    }
}
