<?php

namespace App\Domain\Catalog\Models;

use App\Domain\Customer\Models\CustomerGroup;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'product_id',
    'customer_group_id',
    'min_qty',
    'price',
    'starts_at',
    'ends_at',
    'is_active',
])]
class ProductGroupPrice extends Model
{
    protected function casts(): array
    {
        return [
            'min_qty' => 'decimal:3',
            'price' => 'decimal:2',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function customerGroup(): BelongsTo
    {
        return $this->belongsTo(CustomerGroup::class);
    }

    public function isLiveFor(float $qty): bool
    {
        if (! $this->is_active) {
            return false;
        }
        if ($qty < (float) $this->min_qty) {
            return false;
        }
        $now = now();
        if ($this->starts_at && $now->lt($this->starts_at)) {
            return false;
        }
        if ($this->ends_at && $now->gt($this->ends_at)) {
            return false;
        }

        return true;
    }
}
