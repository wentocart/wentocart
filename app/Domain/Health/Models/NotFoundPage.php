<?php

namespace App\Domain\Health\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A storefront address that answered 404, counted so the merchant can redirect it.
 * Stores the path and the referring site's host only: no IP, no full referrer URL.
 */
class NotFoundPage extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_IGNORED = 'ignored';

    public const STATUS_REDIRECTED = 'redirected';

    protected $table = 'storefront_not_found';

    protected $fillable = [
        'store_id', 'path', 'path_hash', 'language_code', 'hits', 'referrer_host',
        'status', 'redirect_to', 'first_seen_at', 'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'hits' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }
}
