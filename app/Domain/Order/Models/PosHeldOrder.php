<?php

namespace App\Domain\Order\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'store_id',
    'outlet_id',
    'admin_id',
    'reference',
    'customer_id',
    'customer_name',
    'items',
    'discount_amount',
    'note',
])]
class PosHeldOrder extends Model
{
    protected function casts(): array
    {
        return [
            'items' => 'array',
            'discount_amount' => 'decimal:2',
        ];
    }
}
