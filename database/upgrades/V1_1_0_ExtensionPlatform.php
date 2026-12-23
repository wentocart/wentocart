<?php

namespace Database\Upgrades;

use App\Domain\Platform\Upgrade\UpgradePatch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add extension_migrations and extension_meta tables for zero-core-edit extensions.
 */
final class V1_1_0_ExtensionPlatform implements UpgradePatch
{
    public function version(): string
    {
        return '1.1.0';
    }

    public function description(): string
    {
        return 'Add extension_migrations and extension_meta tables.';
    }

    public function up(): void
    {
        if (! Schema::hasTable('extension_migrations')) {
            Schema::create('extension_migrations', function (Blueprint $table): void {
                $table->id();
                $table->string('extension', 120);
                $table->string('migration', 191);
                $table->timestamp('ran_at')->nullable();
                $table->unique(['extension', 'migration']);
            });
        }

        if (! Schema::hasTable('extension_meta')) {
            Schema::create('extension_meta', function (Blueprint $table): void {
                $table->id();
                $table->string('extension', 120);
                $table->string('entity_type', 32);
                $table->unsignedBigInteger('entity_id');
                $table->string('meta_key', 120);
                $table->longText('meta_value')->nullable();
                $table->timestamps();
                $table->unique(['extension', 'entity_type', 'entity_id', 'meta_key'], 'extension_meta_unique');
                $table->index(['entity_type', 'entity_id']);
            });
        }
    }
}
