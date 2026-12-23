<?php

namespace Database\Upgrades;

use App\Domain\Platform\Upgrade\UpgradePatch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add customer_social_identities table for social login extensions.
 */
final class V1_1_0_SocialAuthExtensionApi implements UpgradePatch
{
    public function version(): string
    {
        return '1.1.0';
    }

    public function description(): string
    {
        return 'Add customer_social_identities table for capability-gated social login.';
    }

    public function up(): void
    {
        if (! Schema::hasTable('customer_social_identities')) {
            Schema::create('customer_social_identities', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('customer_id');
                $table->string('provider', 64);
                $table->string('provider_id', 191);
                $table->timestamps();

                $table->unique(['store_id', 'provider', 'provider_id'], 'csi_store_provider_subject_unique');
                $table->index(['customer_id', 'provider'], 'csi_customer_provider_index');
            });
        }
    }
}
