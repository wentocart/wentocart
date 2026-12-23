<?php

namespace App\Support\Hooks;

use App\Domain\Plugin\ActionCatalog;
use App\Domain\Plugin\HookCatalog;

/**
 * Lightweight observer/hook bus for core + future zip plugins.
 *
 * Usage: HookManager::listen('catalog.product.saved', $callback);
 *        HookManager::fire('catalog.product.saved', ['product' => $product]);
 */
class HookManager
{
    /** @var array<string, list<callable>> */
    protected static array $listeners = [];

    public static function listen(string $hook, callable $callback): void
    {
        static::$listeners[$hook][] = $callback;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function fire(string $hook, array $payload = []): array
    {
        $original = $payload;
        $payload = HookCatalog::sanitizePayload($hook, $payload);

        foreach (static::$listeners[$hook] ?? [] as $callback) {
            try {
                $before = $payload;
                $result = $callback($payload);
                if (is_array($result)) {
                    $payload = HookCatalog::clampFilterResult($hook, $before, HookCatalog::sanitizePayload($hook, $result));
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Extension listener for hook '{$hook}' threw an exception: {$e->getMessage()}");
            }
        }

        // Listeners never see or set credentials, but core still needs the ones it sent
        // (checkout reads the new account password after action.checkout.place.before).
        foreach (ActionCatalog::SENSITIVE_KEYS as $key) {
            if (array_key_exists($key, $original)) {
                $payload[$key] = $original[$key];
            }
        }

        return $payload;
    }

    public static function has(string $hook): bool
    {
        return (static::$listeners[$hook] ?? []) !== [];
    }

    public static function flush(): void
    {
        static::$listeners = [];
    }
}
