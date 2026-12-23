<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Plugin\HookCatalog;
use App\Domain\Plugin\PluginManifest;
use App\Support\Hooks\HookManager;
use InvalidArgumentException;

class PluginHooks
{
    public function __construct(protected PluginManifest $manifest) {}

    public function listen(string $hook, callable $callback): void
    {
        if (! $this->manifest->can('hook.listen')) {
            throw new InvalidArgumentException('This app did not declare hook.listen.');
        }
        if (! HookCatalog::allows($hook) || ! in_array($hook, $this->manifest->hooks, true)) {
            throw new InvalidArgumentException('This app cannot listen to '.$hook.'.');
        }
        if ($this->manifest->type !== 'certified' && HookCatalog::changesMoney($hook)) {
            throw new InvalidArgumentException('Only certified apps can listen to '.$hook.'.');
        }
        // Extensions receive plain arrays, never live models: a model would give full database access through its
        // relations and save(), around the capabilities this app declared.
        HookManager::listen($hook, static function (array $payload) use ($callback) {
            $result = $callback(HookCatalog::forExtension($payload));

            return is_array($result) ? HookCatalog::restoreModels($payload, $result) : $result;
        });
    }
}
