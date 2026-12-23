<?php

namespace App\Domain\Plugin\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Which fields extensions never see: login secrets, tokens, gateway payloads, payout and bank details.
 *
 * Used by the Module Query, hook payloads and every SDK read that returns a model as an array, so a new secret
 * column is covered everywhere once its name matches.
 */
final class SecretColumns
{
    /** @var list<string> */
    private const EXACT = [
        'password', 'remember_token', 'config', 'credentials', 'secret', 'api_key', 'token', 'recovery_token',
        'private_key', 'session_id', 'gateway_payload', 'stripe_connect_account_id', 'paypal_merchant_id',
        'razorpay_account_id', 'two_factor_secret', 'two_factor_recovery_codes',
    ];

    /** @var list<string> */
    private const FRAGMENTS = [
        'password', 'secret', 'token', 'totp', 'api_key', 'apikey', 'private_key', 'credential', 'recovery',
        'payout_', 'bank', 'iban', 'ifsc', 'swift', 'routing', 'upi_id', 'card_number', 'cvv',
    ];

    public static function isSecret(string $column): bool
    {
        $column = strtolower($column);
        if (in_array($column, self::EXACT, true)) {
            return true;
        }
        foreach (self::FRAGMENTS as $fragment) {
            if (str_contains($column, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A model's visible attributes as a plain array, without secret fields. Relations are not followed.
     *
     * @return array<string, mixed>
     */
    public static function modelToArray(Model $model): array
    {
        return self::strip($model->attributesToArray());
    }

    /**
     * Remove secret keys from an array, recursively.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function strip(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSecret($key)) {
                continue;
            }
            $out[$key] = self::plain($value);
        }

        return $out;
    }

    /** Turn models and collections inside a payload into plain arrays, leaving scalars and arrays alone. */
    public static function plain(mixed $value): mixed
    {
        if ($value instanceof Model) {
            return self::modelToArray($value);
        }
        if ($value instanceof Collection) {
            return array_map(self::plain(...), $value->all());
        }
        if (is_array($value)) {
            return self::strip($value);
        }
        if (is_object($value) && ! $value instanceof \DateTimeInterface && ! $value instanceof \BackedEnum) {
            // Services, requests and other live objects are not part of the public payload.
            return null;
        }

        return $value;
    }
}
