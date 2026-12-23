<?php

namespace Database\Upgrades;

use App\Domain\Platform\Upgrade\UpgradePatch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migration connectors: keep a customer's password hash from the old shop until the
 * customer's first sign-in (App\Domain\Auth\LegacyPasswords).
 */
final class V1_1_0_CustomerLegacyPassword implements UpgradePatch
{
    public function version(): string
    {
        return '1.1.0';
    }

    public function description(): string
    {
        return 'Add customers.legacy_password (imported password hashes for shop migrations).';
    }

    public function up(): void
    {
        if (! Schema::hasTable('customers') || Schema::hasColumn('customers', 'legacy_password')) {
            return;
        }

        Schema::table('customers', function (Blueprint $table): void {
            $table->text('legacy_password')->nullable();
        });
    }
}
