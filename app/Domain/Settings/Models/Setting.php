<?php

namespace App\Domain\Settings\Models;

use App\Domain\Settings\SecretSettings;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

#[Fillable(['key', 'value'])]
class Setting extends Model
{
    /** Bumped on every save so guest API response caches drop bodies built from old settings. */
    public const VERSION_KEY = 'wento.settings.ver';

    /** @var array<string, mixed>|null */
    protected static ?array $requestMemo = null;

    /** @var array<string, mixed> decrypted secret values for this request */
    protected static array $revealed = [];

    /**
     * Secret keys (see SecretSettings) are stored encrypted; the cache holds the stored
     * (encrypted) values and callers get the plain value.
     */
    public static function getValue(string $key, mixed $default = null): mixed
    {
        $all = static::allCached();
        if (! isset($all[$key])) {
            return $default;
        }
        if (! SecretSettings::isSecretKey($key)) {
            return $all[$key];
        }

        return self::$revealed[$key] ??= SecretSettings::reveal($all[$key]);
    }

    public static function setValue(string $key, mixed $value): void
    {
        $stored = is_array($value) ? (string) json_encode($value) : (string) $value;
        if (SecretSettings::isSecretKey($key)) {
            $stored = SecretSettings::seal($stored);
        }
        static::query()->updateOrCreate(['key' => $key], ['value' => $stored]);
        self::$requestMemo = null;
        self::$revealed = [];
        Cache::forget('wento.settings');
        Cache::forever(self::VERSION_KEY, self::version() + 1);
    }

    public static function version(): int
    {
        return (int) Cache::get(self::VERSION_KEY, 0);
    }

    /**
     * Plain arrays survive database cache when serializable_classes is false.
     * A Collection stored there comes back as __PHP_Incomplete_Class and must
     * not be treated as a hit that returns the caller default.
     *
     * @return array<string, mixed>
     */
    protected static function allCached(): array
    {
        if (self::$requestMemo !== null) {
            return self::$requestMemo;
        }
        self::$revealed = [];

        try {
            $normalized = static::normalize(Cache::get('wento.settings'));
            if ($normalized !== null) {
                return self::$requestMemo = $normalized;
            }
            Cache::forget('wento.settings');
        } catch (\Throwable) {
            Cache::forget('wento.settings');
        }

        try {
            $settings = static::query()->pluck('value', 'key')->all();
        } catch (\Throwable) {
            // Missing settings table during migrate / broken installs.
            return self::$requestMemo = [];
        }

        try {
            Cache::put('wento.settings', $settings, 60);
        } catch (\Throwable) {
            // Cache is optional.
        }

        return self::$requestMemo = $settings;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected static function normalize(mixed $cached): ?array
    {
        if ($cached instanceof Collection) {
            return $cached->all();
        }
        if (is_array($cached)) {
            return $cached;
        }

        return null;
    }
}
