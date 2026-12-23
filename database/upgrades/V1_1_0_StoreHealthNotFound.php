<?php

namespace Database\Upgrades;

use App\Domain\Platform\Upgrade\UpgradePatch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Store Health → Not found: count storefront 404s so merchants can redirect them.
 */
final class V1_1_0_StoreHealthNotFound implements UpgradePatch
{
    public function version(): string
    {
        return '1.1.0';
    }

    public function description(): string
    {
        return 'Add the storefront_not_found table (404 log for Store Health).';
    }

    public function up(): void
    {
        if (Schema::hasTable('storefront_not_found')) {
            return;
        }

        Schema::create('storefront_not_found', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('store_id')->default(0);
            $table->string('path', 500);
            $table->char('path_hash', 40);
            $table->string('language_code', 12)->nullable();
            $table->unsignedInteger('hits')->default(0);
            $table->string('referrer_host', 190)->nullable();
            $table->string('status', 16)->default('open');
            $table->string('redirect_to', 500)->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'path_hash'], 'storefront_not_found_store_path_unique');
            $table->index(['status', 'hits'], 'storefront_not_found_status_hits_index');
        });
    }
}
