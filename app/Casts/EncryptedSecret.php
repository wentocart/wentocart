<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * Security: store a secret (e.g. a TOTP seed) encrypted with APP_KEY, so a database dump or
 * a SELECT on the table does not hand out working second factors.
 *
 * Reads still accept a legacy plaintext value, so a store keeps signing in between deploying
 * the code and running the migration that encrypts existing rows; the next save encrypts it.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
class EncryptedSecret implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return $value === '' ? '' : null;
        }

        return self::decryptOrPlain((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return $value === '' ? '' : null;
        }

        return Crypt::encryptString((string) $value);
    }

    public static function decryptOrPlain(string $value): string
    {
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return $value;
        }
    }
}
