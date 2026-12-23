<?php

namespace Tests\Feature;

use App\Domain\Plugin\ExtensionTables;
use App\Domain\Plugin\Models\InstalledPlugin;
use App\Domain\Plugin\PluginInstaller;
use App\Domain\Plugin\PluginKernel;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use ZipArchive;

/** Regression tests for extension install, update and uninstall fixes in the 1.1.0 review. */
class Release110ExtensionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PluginKernel::reset();
        $this->seed();
    }

    protected function tearDown(): void
    {
        PluginKernel::reset();
        File::deleteDirectory(base_path('extensions/acme'));
        File::deleteDirectory(storage_path('app/extension-stages/acme'));
        parent::tearDown();
    }

    public function test_an_upgrade_that_adds_capabilities_needs_the_admins_approval(): void
    {
        $this->actingAs(Admin::query()->firstOrFail(), 'admin');
        $installer = app(PluginInstaller::class);
        $installer->install($this->zip('perms', '1.0.0', ['settings']));
        $installer->receiveUpload($this->zip('perms', '2.0.0', ['settings', 'customers.read'], 'v2'));

        $this->assertSame(['customers.read'], $installer->pendingStage('acme', 'perms')['new_capabilities']);

        $this->post('/admin/extensions/acme/perms/upgrade')->assertRedirect()->assertSessionHas('error');
        $this->assertSame('1.0.0', $this->row('perms')->version);
        $this->assertStringNotContainsString('v2', File::get(base_path('extensions/acme/perms/src/Plugin.php')));

        $this->post('/admin/extensions/acme/perms/upgrade', ['approve_capabilities' => ['customers.read']])
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame('2.0.0', $this->row('perms')->version);
        $this->assertContains('customers.read', $this->row('perms')->capabilities);
    }

    public function test_a_failed_update_restores_the_previous_files_and_row(): void
    {
        $installer = app(PluginInstaller::class);
        // acme/shop-notes with table "x" and acme/shop with table "notes_x" both map to x_acme_shop_notes_x.
        $installer->install($this->zip('shop-notes', '1.0.0', ['tables.own'], 'first', ['x' => ['columns' => ['body' => 'text?']]]));
        $installer->install($this->zip('shop', '1.0.0', ['settings'], 'v1'));

        try {
            $installer->update($this->zip('shop', '2.0.0', ['settings', 'tables.own'], 'v2', ['notes_x' => ['columns' => ['body' => 'text?']]]), null, null, ['tables.own']);
            $this->fail('Colliding update was accepted.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Previous version was restored', $e->errors()['zip'][0]);
            $this->assertStringContainsString('acme/shop-notes', $e->errors()['zip'][0]);
        }

        $this->assertSame('1.0.0', $this->row('shop')->version);
        $this->assertNotContains('tables.own', $this->row('shop')->capabilities);
        $this->assertStringContainsString('v1', File::get(base_path('extensions/acme/shop/src/Plugin.php')));
    }

    public function test_a_failed_install_leaves_no_files_row_or_tables_behind(): void
    {
        $installer = app(PluginInstaller::class);
        $installer->install($this->zip('shop-notes', '1.0.0', ['tables.own'], 'first', ['x' => ['columns' => ['body' => 'text?']]]));

        try {
            $installer->install($this->zip('shop', '1.0.0', ['tables.own'], 'v1', [
                'a' => ['columns' => ['body' => 'text?']],
                'notes_x' => ['columns' => ['body' => 'text?']],
            ]));
            $this->fail('Colliding install was accepted.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertNull(InstalledPlugin::query()->where('vendor', 'acme')->where('name', 'shop')->first());
        $this->assertDirectoryDoesNotExist(base_path('extensions/acme/shop'));
        $this->assertFalse(Schema::hasTable(ExtensionTables::physicalName('acme', 'shop', 'a')));
        // The other app's table is untouched.
        $this->assertTrue(Schema::hasTable(ExtensionTables::physicalName('acme', 'shop-notes', 'x')));
    }

    public function test_uninstall_removes_the_extensions_data_and_uploads(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        // The test schema predates the 1.1.0 patch that adds extension_meta.
        (new \Database\Upgrades\V1_1_0_ExtensionPlatform)->up();
        $installer = app(PluginInstaller::class);
        $installer->install($this->zip('cleanup', '1.0.0', ['settings', 'tables.own'], 'v1', ['rows' => ['columns' => ['body' => 'text?']]]));

        DB::table('extension_meta')->insert([
            'extension' => 'acme/cleanup', 'entity_type' => 'product', 'entity_id' => 1, 'meta_key' => 'k', 'meta_value' => 'v',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('extension_meta')->insert([
            'extension' => 'acme/other', 'entity_type' => 'product', 'entity_id' => 1, 'meta_key' => 'k', 'meta_value' => 'v',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Storage::disk('public')->put('extensions/acme/cleanup/uploads/a.png', 'x');
        Storage::disk('local')->put('extensions/acme/cleanup/files/a.pdf', 'x');
        Storage::disk('public')->put('extensions/acme/other/uploads/b.png', 'x');

        $installer->uninstall('acme', 'cleanup');

        $this->assertSame(0, DB::table('extension_meta')->where('extension', 'acme/cleanup')->count());
        $this->assertSame(1, DB::table('extension_meta')->where('extension', 'acme/other')->count());
        $this->assertFalse(Storage::disk('public')->exists('extensions/acme/cleanup/uploads/a.png'));
        $this->assertFalse(Storage::disk('local')->exists('extensions/acme/cleanup/files/a.pdf'));
        $this->assertTrue(Storage::disk('public')->exists('extensions/acme/other/uploads/b.png'));
        $this->assertFalse(Schema::hasTable(ExtensionTables::physicalName('acme', 'cleanup', 'rows')));
        // Files stay on disk so the extension can be installed again.
        $this->assertFileExists(base_path('extensions/acme/cleanup/app.json'));
    }

    public function test_the_unsafe_extension_migration_runner_is_gone(): void
    {
        $this->assertFalse(method_exists(ExtensionTables::class, 'runMigrations'));
    }

    protected function row(string $name): InstalledPlugin
    {
        return InstalledPlugin::query()->where('vendor', 'acme')->where('name', $name)->firstOrFail();
    }

    /**
     * @param  list<string>  $capabilities
     * @param  array<string, mixed>  $tables
     */
    protected function zip(string $name, string $version, array $capabilities, string $marker = 'v1', array $tables = []): UploadedFile
    {
        $class = str_replace(' ', '', ucwords(str_replace('-', ' ', $name)));
        $manifest = [
            'vendor' => 'acme',
            'name' => $name,
            'display_name' => ucfirst($name),
            'version' => $version,
            'type' => 'safe',
            'capabilities' => $capabilities,
        ];
        if ($tables !== []) {
            $manifest['tables'] = $tables;
        }
        $path = storage_path('framework/testing/'.uniqid('life_', true).'.zip');
        @mkdir(dirname($path), 0777, true);
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('app.json', json_encode($manifest));
        $zip->addFromString('README.md', "# Test\n");
        $zip->addFromString('src/Plugin.php', <<<PHP
<?php
namespace Modules\\Acme\\{$class};
use App\\Domain\\Plugin\\Support\\BasePlugin;
// {$marker}
class Plugin extends BasePlugin {
    public function boot(): void {}
    public function adminSchema(): array { return ['title' => 'T', 'fields' => []]; }
}
PHP);
        $zip->close();

        return new UploadedFile($path, $name.'.zip', 'application/zip', null, true);
    }
}
