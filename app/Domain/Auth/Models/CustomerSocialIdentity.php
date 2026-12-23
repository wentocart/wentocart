<?php

namespace App\Domain\Auth\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Core persistence for third-party OAuth subject links per shop and customer.
 */
class CustomerSocialIdentity extends Model
{
    protected $table = 'customer_social_identities';

    protected $fillable = [
        'store_id',
        'customer_id',
        'provider',
        'provider_id',
    ];

    protected $casts = [
        'store_id' => 'integer',
        'customer_id' => 'integer',
    ];
}
