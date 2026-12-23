<?php

namespace App\Domain\Marketplace\Models;

use App\Casts\SellerHtml;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'seller_id', 'language_code', 'shop_name', 'description',
    'store_policy', 'shipping_policy', 'return_policy', 'vacation_message',
])]
class SellerTranslation extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'description' => SellerHtml::class,
            'store_policy' => SellerHtml::class,
            'shipping_policy' => SellerHtml::class,
            'return_policy' => SellerHtml::class,
            'vacation_message' => SellerHtml::class,
        ];
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class);
    }
}
