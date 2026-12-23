<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Security: a JSON array column (like the built-in `array` cast) whose secret-looking values are
 * stored encrypted with APP_KEY, e.g. payment_methods.config `secret`, `key_secret`,
 * `webhook_secret`, `api_key`. A database dump or SELECT on the table no longer hands out working
 * gateway credentials.
 *
 * Only the values are encrypted, not the whole column: the column stays valid JSON (MySQL has a
 * json_valid CHECK on it) and JSON-path queries on non-secret keys such as `config->extension`
 * keep working. Reads accept legacy plaintext, so rows read fine before the migration that
 * encrypts them has run; the next save encrypts them.
 *
 * @implements CastsAttributes<array<string, mixed>|null, string|null>
 */
class EncryptedSecretsJson implements CastsAttributes
{
    /** Key fragments that mark a value as a secret (case-insensitive substring match). */
    public const SECRET_FRAGMENTS = [
        'secret', 'password', 'passphrase', 'private_key', 'api_key', 'apikey',
        'access_token', 'auth_token', 'refresh_token', 'signing_key', 'salt',
    ];

    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }
        $decoded = is_array($value) ? $value : json_decode((string) $value, true);
        if (! is_array($decoded)) {
            return null;
        }

        return self::decryptSecrets($decoded);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (! is_array($value)) {
            $value = (array) $value;
        }

        return json_encode(self::encryptSecrets($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null;
    }

    public static function isSecretKey(int|string $key): bool
    {
        if (! is_string($key)) {
            return false;
        }
        $key = strtolower($key);
        foreach (self::SECRET_FRAGMENTS as $fragment) {
            if (str_contains($key, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function encryptSecrets(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = self::encryptSecrets($v);
            } elseif (is_string($v) && $v !== '' && self::isSecretKey($k) && ! self::isCiphertext($v)) {
                $data[$k] = Crypt::encryptString($v);
            }
        }

        return $data;
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function decryptSecrets(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = self::decryptSecrets($v);
            } elseif (is_string($v) && $v !== '' && self::isSecretKey($k)) {
                $data[$k] = EncryptedSecret::decryptOrPlain($v);
            }
        }

        return $data;
    }

    /**
     * Encrypt (or, with $encrypt false, decrypt) the secret values of every row of a JSON column.
     * Idempotent: values that already decrypt are left alone. Used by the migration and the
     * live-shop upgrade patch.
     */
    public static function rewriteColumn(string $table, string $column, bool $encrypt = true): int
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return 0;
        }
        $changed = 0;
        DB::table($table)->whereNotNull($column)->orderBy('id')->select(['id', $column])
            ->chunkById(200, function ($rows) use ($table, $column, $encrypt, &$changed) {
                foreach ($rows as $row) {
                    $config = json_decode((string) $row->{$column}, true);
                    if (! is_array($config)) {
                        continue;
                    }
                    $next = $encrypt ? self::encryptSecrets($config) : self::decryptSecrets($config);
                    if ($next === $config) {
                        continue;
                    }
                    DB::table($table)->where('id', $row->id)->update([
                        $column => json_encode($next, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ]);
                    $changed++;
                }
            });

        return $changed;
    }

    public static function isCiphertext(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }
}
