<?php

namespace App\Domain\Order\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'store_id',
    'warehouse_id',
    'name',
    'code',
    'address',
    'city',
    'country_code',
    'phone',
    'email',
    'default_tax_rate',
    'receipt_header',
    'receipt_footer',
    'is_active',
])]
class PosOutlet extends Model
{
    protected function casts(): array
    {
        return [
            'default_tax_rate' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }
}
