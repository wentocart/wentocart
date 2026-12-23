<?php

namespace Database\Upgrades;

use App\Domain\Platform\Upgrade\UpgradePatch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admin moderation locks for the marketplace (security fix R31): when an admin disables a
 * seller listing, hides a seller shop or disables a seller discount, `admin_locked` is set and
 * the seller can no longer switch it back on. Only an admin clears it.
 * Release ZIPs do not ship database/migrations, so upgrades get the columns here.
 * Idempotent: every step checks the current state first.
 */
final class V1_1_0_MarketplaceAdminLocks implements UpgradePatch
{
    public const TABLES = ['sellers', 'seller_products', 'seller_discounts'];

    public function version(): string
    {
        return '1.1.0';
    }

    public function description(): string
    {
        return 'Add admin moderation locks to seller shops, listings and discounts.';
    }

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, 'admin_locked')) {
                continue;
            }
            Schema::table($table, function (Blueprint $t): void {
                $t->boolean('admin_locked')->default(false);
            });
        }
    }
}
