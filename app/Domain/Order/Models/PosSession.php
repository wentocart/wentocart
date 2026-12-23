<?php

namespace App\Domain\Order\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'store_id',
    'outlet_id',
    'admin_id',
    'register_name',
    'opening_cash',
    'closing_cash',
    'expected_cash',
    'cash_sales',
    'card_sales',
    'other_sales',
    'variance',
    'status',
    'opened_at',
    'closed_at',
    'notes',
])]
class PosSession extends Model
{
    protected function casts(): array
    {
        return [
            'opening_cash' => 'decimal:2',
            'closing_cash' => 'decimal:2',
            'expected_cash' => 'decimal:2',
            'cash_sales' => 'decimal:2',
            'card_sales' => 'decimal:2',
            'other_sales' => 'decimal:2',
            'variance' => 'decimal:2',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function outlet(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(PosOutlet::class, 'outlet_id');
    }

    public function cashMovements(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PosCashMovement::class, 'pos_session_id')->orderByDesc('id');
    }
}
