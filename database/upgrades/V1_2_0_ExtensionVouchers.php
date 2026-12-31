<?php

namespace Database\Upgrades;

use App\Domain\Platform\Upgrade\UpgradePatch;
use App\Domain\Plugin\Support\ModuleDiscounts;

/** discount_rules.extension: which extension made a voucher, so that it can only change its own. Idempotent. */
final class V1_2_0_ExtensionVouchers implements UpgradePatch
{
    public function version(): string
    {
        return '1.2.0';
    }

    public function description(): string
    {
        return 'Remember which extension made a voucher.';
    }

    public function up(): void
    {
        ModuleDiscounts::ensureStorage();
    }
}
