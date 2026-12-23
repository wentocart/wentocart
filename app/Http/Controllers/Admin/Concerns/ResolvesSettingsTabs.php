<?php

namespace App\Http\Controllers\Admin\Concerns;

use Illuminate\Http\Request;

/**
 * Combined settings pages (Orders, Products, Customers) show one tab per permission.
 * An admin who holds only a tab permission (for example settings.cart) sees only that
 * tab; the main permission (settings.orders) grants every tab through PageCatalog.
 */
trait ResolvesSettingsTabs
{
    /**
     * @param  array<string, string>  $tabPermissions  tab key => permission slug, main tab first
     * @return array{0: string, 1: list<string>} [current tab, allowed tabs]
     */
    protected function resolveSettingsTab(Request $request, array $tabPermissions): array
    {
        $admin = $request->user('admin');
        $allowed = [];
        foreach ($tabPermissions as $tab => $permission) {
            if ($admin && $admin->hasPermission($permission)) {
                $allowed[] = $tab;
            }
        }
        if ($allowed === []) {
            abort(403, 'You do not have permission to perform this action.');
        }
        $tab = (string) $request->query('tab', $allowed[0]);
        if (! in_array($tab, $allowed, true)) {
            $tab = $allowed[0];
        }

        return [$tab, $allowed];
    }
}
