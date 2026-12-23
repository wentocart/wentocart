<?php

namespace Database\Upgrades;

use App\Domain\Platform\Upgrade\UpgradePatch;
use App\Domain\Store\Models\Store;
use App\Domain\Theme\Models\Theme;
use App\Domain\Theme\ThemeRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add themes lifecycle table for zero-core-edit theme management and rollback.
 */
final class V1_1_0_ThemeLifecycle implements UpgradePatch
{
    public function version(): string
    {
        return '1.1.0';
    }

    public function description(): string
    {
        return 'Add themes table for lifecycle metadata, checksums, and rollback targets.';
    }

    public function up(): void
    {
        if (! Schema::hasTable('themes')) {
            Schema::create('themes', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 64)->unique();
                $table->string('name', 120);
                $table->string('version', 32)->default('1.0.0');
                $table->unsignedInteger('schema_version')->default(1);
                $table->string('package_type', 32)->default('spa-dist');
                $table->string('parent_code', 64)->nullable();
                $table->string('checksum', 64)->nullable();
                $table->string('install_source', 32)->default('bundled');
                $table->string('status', 32)->default('disabled')->index();
                $table->string('previous_version', 32)->nullable();
                $table->string('rollback_target', 255)->nullable();
                $table->timestamp('previewed_at')->nullable();
                $table->timestamp('installed_at')->nullable();
                $table->timestamp('activated_at')->nullable();
                $table->json('enabled_stores')->nullable();
                $table->json('manifest_meta')->nullable();
                $table->text('error_log')->nullable();
                $table->timestamps();
            });
        }

        // Backfill existing bundled/installed themes into DB lifecycle records.
        try {
            $registry = app(ThemeRegistry::class);
            $activeCodes = Store::query()->pluck('theme')->map(fn ($t) => $registry->canonical((string) $t))->all();
            foreach ($registry->all() as $manifest) {
                $status = in_array($manifest->name, $activeCodes, true)
                    ? Theme::STATUS_ACTIVE
                    : Theme::STATUS_DISABLED;
                $registry->syncRecord($manifest, status: $status);
            }
        } catch (\Throwable) {
        }
    }
}
