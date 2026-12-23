<?php

namespace App\Domain\Plugin;

use App\Domain\Plugin\Models\InstalledPlugin;
use App\Support\Hooks\HookManager;

/**
 * module.install / enable / disable / uninstall .before and .after, so extensions can react to other
 * extensions arriving or leaving (for example a reports app adding a payment app's data).
 */
class InstalledPluginObserver
{
    public function creating(InstalledPlugin $plugin): void
    {
        $this->fire('module.install.before', $plugin);
    }

    public function created(InstalledPlugin $plugin): void
    {
        $this->fire('module.install.after', $plugin);
    }

    public function updating(InstalledPlugin $plugin): void
    {
        if ($plugin->isDirty('is_enabled')) {
            $this->fire($plugin->is_enabled ? 'module.enable.before' : 'module.disable.before', $plugin);
        }
    }

    public function updated(InstalledPlugin $plugin): void
    {
        if ($plugin->wasChanged('is_enabled')) {
            $this->fire($plugin->is_enabled ? 'module.enable.after' : 'module.disable.after', $plugin);
        }
    }

    public function deleting(InstalledPlugin $plugin): void
    {
        $this->fire('module.uninstall.before', $plugin);
    }

    public function deleted(InstalledPlugin $plugin): void
    {
        $this->fire('module.uninstall.after', $plugin);
    }

    protected function fire(string $hook, InstalledPlugin $plugin): void
    {
        HookManager::fire($hook, [
            'id' => $plugin->vendor.'/'.$plugin->name,
            'vendor' => (string) $plugin->vendor,
            'name' => (string) $plugin->name,
            'version' => (string) $plugin->version,
            'enabled' => (bool) $plugin->is_enabled,
        ]);
    }
}
