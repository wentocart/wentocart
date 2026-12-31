<?php

namespace Tests\Feature;

use App\Domain\Platform\Upgrade\PlatformMeta;
use App\Domain\Platform\Upgrade\PlatformUpgradeService;
use App\Domain\Plugin\ExtensionTables;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\Support\ModuleTables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class ModuleTablesTest extends TestCase
{
    use RefreshDatabase;

    private function manifest(array $columns = ['body' => 'text?', 'status' => 'string:16'], array $caps = ['tables.own']): PluginManifest
    {
        return PluginManifest::fromArray([
            'vendor' => 'acme', 'name' => 'notes', 'version' => '1.0.0', 'type' => 'safe', 'capabilities' => $caps,
            'tables' => ['notes' => ['columns' => $columns, 'indexes' => [['status']]]],
        ], '');
    }

    public function test_declared_table_is_created_used_and_extended_without_losing_rows(): void
    {
        ExtensionTables::sync($this->manifest());
        ExtensionTables::sync($this->manifest());
        $tables = new ModuleTables($this->manifest());
        $tables->insert('notes', ['body' => 'a', 'status' => 'open']);
        $tables->insert('notes', ['body' => 'b', 'status' => 'closed']);
        $this->assertSame(1, $tables->update('notes', ['status' => 'open'], ['body' => 'c']));
        $this->assertSame('c', $tables->rows('notes', ['status' => ['open']])[0]['body']);

        $wider = $this->manifest(['body' => 'text?', 'status' => 'string:16', 'score' => 'integer']);
        ExtensionTables::sync($wider);
        $this->assertTrue(Schema::hasColumn('x_acme_notes_notes', 'score'));
        $this->assertSame(2, (new ModuleTables($wider))->count('notes'));
        $this->assertSame(1, $tables->delete('notes', ['status' => 'closed']));
    }

    public function test_core_tables_undeclared_columns_and_missing_capability_are_refused(): void
    {
        ExtensionTables::sync($this->manifest());
        $tables = new ModuleTables($this->manifest());
        foreach ([
            fn () => $tables->rows('customers'),
            fn () => $tables->rows('notes', ['password' => 'x']),
            fn () => $tables->delete('notes', []),
            fn () => $this->manifest(caps: []),
            fn () => $this->manifest(['body' => 'text; drop table orders']),
        ] as $attempt) {
            try {
                $attempt();
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);

                continue;
            }
            $this->fail('Expected the call to be refused.');
        }
    }

    public function test_failed_upgrade_can_be_retried(): void
    {
        $file = database_path('upgrades/V1_1_0_ZzRetryProbe.php');
        File::put($file, '<?php namespace Database\Upgrades; final class V1_1_0_ZzRetryProbe implements \App\Domain\Platform\Upgrade\UpgradePatch { public static bool $fail = true; public static int $ran = 0; public function version(): string { return "1.1.0"; } public function description(): string { return "probe"; } public function up(): void { if (self::$fail) { throw new \RuntimeException("stop"); } self::$ran++; } }');
        try {
            PlatformMeta::stamp('1.0.0');
            try {
                (new PlatformUpgradeService)->apply();
                $this->fail('Expected the upgrade to fail.');
            } catch (RuntimeException) {
            }
            $this->assertSame('1.0.0', PlatformMeta::installedVersion());
            \Database\Upgrades\V1_1_0_ZzRetryProbe::$fail = false;
            (new PlatformUpgradeService)->apply();
            $this->assertSame((string) config('wento.version'), PlatformMeta::installedVersion());
            $this->assertSame(1, \Database\Upgrades\V1_1_0_ZzRetryProbe::$ran);
        } finally {
            File::delete($file);
        }
    }
}
