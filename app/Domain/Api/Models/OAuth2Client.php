<?php

namespace App\Domain\Api\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'name',
    'client_id',
    'client_secret_hash',
    'redirect_uris',
    'scopes',
    'is_confidential',
    'is_enabled',
])]
class OAuth2Client extends Model
{
    protected $table = 'oauth2_clients';

    protected function casts(): array
    {
        return [
            'redirect_uris' => 'array',
            'scopes' => 'array',
            'is_confidential' => 'boolean',
            'is_enabled' => 'boolean',
        ];
    }

    public function verifySecret(string $secret): bool
    {
        return password_verify($secret, $this->client_secret_hash);
    }
}
