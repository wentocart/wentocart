<?php

namespace Database\Upgrades;

use App\Domain\Auth\Models\Permission;
use App\Domain\Auth\PageCatalog;
use App\Domain\Platform\Upgrade\UpgradePatch;
use Illuminate\Support\Facades\Schema;

/**
 * Adds permission rows for staff pages that are new in 1.1.0 (for example orders.pos,
 * split out of catalog.products by security fix R10) so they can be given to roles.
 * Fresh installs get them from CoreSeeder; release ZIPs do not ship migrations.
 * Only inserts missing rows; roles are not changed.
 */
final class V1_1_0_PagePermissions implements UpgradePatch
{
    public function version(): string
    {
        return '1.1.0';
    }

    public function description(): string
    {
        return 'Add permission rows for new staff pages (point of sale and others).';
    }

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }
        $existing = Permission::query()->pluck('slug')->all();
        $now = now();
        $rows = [];
        foreach (PageCatalog::seedPermissions() as $slug => [$group, $name]) {
            if (in_array($slug, $existing, true)) {
                continue;
            }
            $rows[] = ['slug' => $slug, 'name' => $name, 'group' => $group, 'created_at' => $now, 'updated_at' => $now];
        }
        if ($rows !== []) {
            Permission::query()->insert($rows);
        }
    }
}
