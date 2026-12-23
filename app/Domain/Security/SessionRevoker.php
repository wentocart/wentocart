<?php

namespace App\Domain\Security;

use App\Domain\Customer\Models\Customer;
use App\Domain\Customer\ShopSessionGuard;
use App\Models\Admin;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * Kill every session and login token of a user except the current one.
 *
 * File and database session payloads hold the login as
 * `login_{guard}_{sha1(guard class)} => user id`, so ownership can be proven
 * without trusting filenames. The payload is stored JSON- (or PHP-) serialized,
 * the whole blob encrypted when session.encrypt is on (EncryptedStore), and
 * base64-wrapped by the database handler; decodePayload() undoes all three.
 *
 * Call after every password change so sessions and tokens stolen with the old
 * password die.
 */
final class SessionRevoker
{
    public static function revokeOthers(string $guard, int|string $userId): int
    {
        $killed = self::revokeTokens($guard, $userId);
        try {
            $killed += match ((string) config('session.driver')) {
                'database' => self::revokeDatabase($guard, $userId),
                'file' => self::revokeFiles($guard, $userId),
                // cookie/array: nothing server-side to remove. redis/memcached/dynamodb
                // cannot be enumerated; those sessions fall back to remember_token rotation.
                default => 0,
            };
        } catch (Throwable $e) {
            Log::warning('Session revocation failed.', ['guard' => $guard, 'error' => $e->getMessage()]);
        }

        return $killed;
    }

    /**
     * Delete the user's Sanctum login tokens except the one making this request.
     * Admin Integration tokens (no role:admin ability) are deliberate, IP/permission
     * scoped credentials and are managed on their own screen, so they are kept.
     */
    public static function revokeTokens(string $guard, int|string $userId): int
    {
        try {
            $model = $guard === 'admin' ? Admin::class : Customer::class;
            $query = PersonalAccessToken::query()
                ->where('tokenable_type', (new $model)->getMorphClass())
                ->where('tokenable_id', $userId);
            $current = self::currentTokenId($guard, $userId);
            if ($current !== null) {
                $query->where('id', '!=', $current);
            }
            if ($guard === 'admin') {
                $ids = $query->get(['id', 'abilities'])
                    ->filter(fn (PersonalAccessToken $t) => in_array('role:admin', (array) $t->abilities, true))
                    ->pluck('id')
                    ->all();

                return $ids === [] ? 0 : PersonalAccessToken::query()->whereKey($ids)->delete();
            }

            return $query->delete();
        } catch (Throwable $e) {
            Log::warning('Token revocation failed.', ['guard' => $guard, 'error' => $e->getMessage()]);

            return 0;
        }
    }

    protected static function currentTokenId(string $guard, int|string $userId): ?int
    {
        try {
            $user = Auth::guard($guard)->user();
        } catch (Throwable) {
            return null;
        }
        if ($user === null || (string) $user->getAuthIdentifier() !== (string) $userId || ! method_exists($user, 'currentAccessToken')) {
            return null;
        }
        $token = $user->currentAccessToken();

        return $token instanceof PersonalAccessToken ? (int) $token->getKey() : null;
    }

    protected static function loginKey(string $guard): string
    {
        $class = $guard === 'customer' ? ShopSessionGuard::class : SessionGuard::class;

        return 'login_'.$guard.'_'.sha1($class);
    }

    protected static function currentId(): ?string
    {
        try {
            $id = session()->getId();

            return $id !== '' ? $id : null;
        } catch (Throwable) {
            return null;
        }
    }

    protected static function revokeFiles(string $guard, int|string $userId): int
    {
        $dir = (string) config('session.files', storage_path('framework/sessions'));
        if (! is_dir($dir)) {
            return 0;
        }
        $key = self::loginKey($guard);
        $current = self::currentId();
        $killed = 0;
        foreach (glob($dir.'/*') ?: [] as $file) {
            if (! is_file($file) || ($current !== null && basename((string) $file) === $current)) {
                continue;
            }
            try {
                $contents = file_get_contents((string) $file);
                if (! is_string($contents)) {
                    continue;
                }
                $payload = self::decodePayload($contents);
                if ($payload !== null && self::payloadBelongsTo($payload, $key, $userId) && @unlink((string) $file)) {
                    $killed++;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $killed;
    }

    protected static function revokeDatabase(string $guard, int|string $userId): int
    {
        $table = (string) config('session.table', 'sessions');
        $connection = config('session.connection');
        $db = DB::connection(is_string($connection) && $connection !== '' ? $connection : null);
        $key = self::loginKey($guard);
        $current = self::currentId();
        $doomed = [];
        foreach ($db->table($table)->select(['id', 'payload'])->cursor() as $row) {
            $id = (string) ($row->id ?? '');
            if ($id === '' || ($current !== null && $id === $current)) {
                continue;
            }
            $payload = self::decodePayload((string) ($row->payload ?? ''));
            if ($payload !== null && self::payloadBelongsTo($payload, $key, $userId)) {
                $doomed[] = $id;
            }
        }
        $killed = 0;
        foreach (array_chunk($doomed, 500) as $chunk) {
            $killed += $db->table($table)->whereIn('id', $chunk)->delete();
        }

        return $killed;
    }

    /**
     * @return array<mixed>|null
     */
    protected static function decodePayload(string $raw): ?array
    {
        if ($raw === '') {
            return null;
        }
        // File handler stores as-is; database handler base64-wraps. Try raw first: an
        // encrypted file payload is itself base64 and would decode to the cipher JSON.
        $candidates = [$raw];
        $decoded = base64_decode($raw, true);
        if (is_string($decoded) && $decoded !== '') {
            $candidates[] = $decoded;
        }
        foreach ($candidates as $candidate) {
            $plain = $candidate;
            try {
                // EncryptedStore encrypts the serialized string with serialize=true.
                $plain = app('encrypter')->decrypt($candidate);
            } catch (Throwable) {
                // Not encrypted (session.encrypt off) — use as-is.
            }
            if (! is_string($plain) || $plain === '') {
                continue;
            }
            $data = json_decode($plain, true);
            if (! is_array($data)) {
                $data = @unserialize($plain, ['allowed_classes' => false]);
            }
            if (is_array($data)) {
                return $data;
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $payload
     */
    protected static function payloadBelongsTo(array $payload, string $key, int|string $userId): bool
    {
        if (! array_key_exists($key, $payload)) {
            return false;
        }
        $stored = $payload[$key];
        if (is_string($stored)) {
            try {
                $stored = app('encrypter')->decrypt($stored);
            } catch (Throwable) {
                // Plain (unencrypted) session value — compare as-is.
            }
        }

        return (string) $stored === (string) $userId;
    }
}
