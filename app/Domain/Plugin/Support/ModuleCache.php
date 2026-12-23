<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Plugin\PluginManifest;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/** Short-lived shared state, scoped to the calling extension. */
final class ModuleCache
{
    public function __construct(private PluginManifest $manifest) {}

    public function update(string $key, int $seconds, callable $update): array
    {
        if (! $this->manifest->can('settings')) {
            throw new InvalidArgumentException('This app did not declare settings.');
        }

        $prefix = 'extension-cache:'.$this->manifest->id().':'.hash('sha256', $key);
        $seconds = max(1, min(3600, $seconds));

        return Cache::lock($prefix.':lock', 10)->block(3, function () use ($prefix, $seconds, $update): array {
            $value = $update(Cache::get($prefix, []));
            Cache::put($prefix, $value, $seconds);

            return $value;
        });
    }
}
