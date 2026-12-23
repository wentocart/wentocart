<?php

namespace Tests\Feature;

use App\Domain\Customer\Models\Customer;
use App\Domain\Order\Models\Order;
use App\Domain\Platform\Upgrade\PlatformMeta;
use App\Domain\Platform\Upgrade\ReleaseFileSync;
use App\Domain\Platform\Upgrade\SqlStatementSplitter;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\Support\ModuleOrdersWrite;
use App\Domain\Settings\ShopSetting;
use App\Domain\Store\StoreContext;
use App\Http\Controllers\Admin\PlatformUpgradeController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * 1.1.0 phase 5: checkout, upgrade, restore and schema fixes.
 */
class Release110CoreFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_express_checkout_follows_catalog_only_mode(): void
    {
        $this->seed();
        ShopSetting::put('products.catalog_mode', true);

        $this->postJson('/api/v1/checkout/express', [
            'wallet_type' => 'apple_pay',
            'payment_token' => 'tok_test',
            'email' => 'shopper@example.test',
            'payment_method_id' => 1,
        ])->assertStatus(422)->assertJsonPath('message', 'This shop is catalog-only.');
    }

    public function test_storefront_stays_offline_while_upgrade_patches_are_pending(): void
    {
        PlatformMeta::stamp('1.0.0');
        $this->assertTrue(PlatformMeta::upgradePending());
        $this->get('/')->assertStatus(503)->assertSee('We are upgrading the store');

        PlatformMeta::stamp((string) config('wento.version'));
        $this->assertFalse(PlatformMeta::upgradePending());
    }

    public function test_upgrade_needs_a_recent_backup_with_a_database_copy(): void
    {
        $dir = storage_path('framework/testing/'.uniqid('bk_', true));
        File::ensureDirectoryExists($dir);
        File::put($dir.'/database.sql', 'SELECT 1;');
        File::put($dir.'/core.zip', 'zip');
        $good = [
            'created_at' => now()->toIso8601String(),
            'path' => $dir,
            'database_file' => 'database.sql',
            'database_bytes' => 9,
            'core_file' => 'core.zip',
            'core_bytes' => 3,
        ];
        $check = function (array $backup, bool $replacesFiles = false): ?string {
            $method = new \ReflectionMethod(PlatformUpgradeController::class, 'backupProblem');

            return $method->invoke(app(PlatformUpgradeController::class), $backup === [] ? [] : [$backup], $replacesFiles);
        };

        $this->assertNull($check($good, true));
        $this->assertStringContainsString('backup first', (string) $check([]));
        $this->assertStringContainsString('more than a day old', (string) $check(['created_at' => now()->subDays(3)->toIso8601String()] + $good));
        $this->assertStringContainsString('no database copy', (string) $check(['database_bytes' => 0] + $good));
        $this->assertStringContainsString('no database copy', (string) $check(['database_file' => 'gone.sql'] + $good));
        $this->assertStringContainsString('no copy of the shop files', (string) $check(['core_file' => null] + $good, true));
        $this->assertNull($check(['core_file' => null] + $good, false));

        File::deleteDirectory($dir);
    }

    public function test_release_sync_mirrors_code_and_keeps_shop_data(): void
    {
        $base = storage_path('framework/testing/'.uniqid('sync_', true));
        $release = $base.'/release';
        $shop = $base.'/shop';
        $files = [
            "$release/app/New.php" => 'new',
            "$release/app/Changed.php" => 'v2',
            "$release/vendor/lib/Fixed.php" => 'patched',
            "$release/public/index.php" => 'front v2',
            "$release/extensions/weblytic/index.php" => 'guard',
            "$release/extensions/weblytic/wtsstripe/app.json" => '{"v":2}',
            "$release/config/wento.php" => 'cfg v2',
            "$release/config/admin-path.php" => 'release admin path',
            "$release/artisan" => 'artisan v2',
            "$release/.env" => 'RELEASE ENV',
            "$shop/app/Changed.php" => 'v1',
            "$shop/app/Removed.php" => 'old',
            "$shop/vendor/lib/Gone.php" => 'old lib',
            "$shop/public/custom.txt" => 'merchant file',
            "$shop/database/database.sqlite" => 'shop db',
            "$shop/config/admin-path.php" => 'shop admin path',
            "$shop/storage/app/upload.jpg" => 'upload',
            "$shop/extensions/acme/thing/app.json" => '{}',
            "$shop/.env" => 'SHOP ENV',
        ];
        foreach ($files as $path => $body) {
            File::ensureDirectoryExists(dirname($path));
            File::put($path, $body);
        }
        File::ensureDirectoryExists("$release/database");

        app(ReleaseFileSync::class)->sync($release, $shop);

        $this->assertSame('new', File::get("$shop/app/New.php"));
        $this->assertSame('v2', File::get("$shop/app/Changed.php"));
        $this->assertFileDoesNotExist("$shop/app/Removed.php");
        $this->assertSame('patched', File::get("$shop/vendor/lib/Fixed.php"));
        $this->assertFileDoesNotExist("$shop/vendor/lib/Gone.php");
        $this->assertSame('front v2', File::get("$shop/public/index.php"));
        $this->assertSame('guard', File::get("$shop/extensions/weblytic/index.php"));
        $this->assertSame('{"v":2}', File::get("$shop/extensions/weblytic/wtsstripe/app.json"));
        $this->assertSame('artisan v2', File::get("$shop/artisan"));
        $this->assertSame('cfg v2', File::get("$shop/config/wento.php"));
        // Shop data stays.
        $this->assertSame('merchant file', File::get("$shop/public/custom.txt"));
        $this->assertSame('shop db', File::get("$shop/database/database.sqlite"));
        $this->assertSame('shop admin path', File::get("$shop/config/admin-path.php"));
        $this->assertSame('upload', File::get("$shop/storage/app/upload.jpg"));
        $this->assertFileExists("$shop/extensions/acme/thing/app.json");
        $this->assertSame('SHOP ENV', File::get("$shop/.env"));

        File::deleteDirectory($base);
    }

    public function test_sql_splitter_handles_real_dumps(): void
    {
        $sql = "-- MySQL dump\n/*!40101 SET NAMES utf8mb4 */;\n--\n-- Table structure for table `p`\n--\n\n"
            ."DROP TABLE IF EXISTS `p`;\nCREATE TABLE `p` (`d` text);\n# note\n"
            ."INSERT INTO `p` VALUES ('a;\nb'),('it\\'s; -- text'),(\"x\"\"y;\");\n"
            ."DELIMITER ;;\nCREATE TRIGGER t BEFORE INSERT ON p FOR EACH ROW BEGIN SET NEW.d = 'z'; END ;;\nDELIMITER ;\n"
            ."INSERT INTO `p` VALUES ('/* kept */');\n";

        $this->assertSame([
            '/*!40101 SET NAMES utf8mb4 */',
            'DROP TABLE IF EXISTS `p`',
            'CREATE TABLE `p` (`d` text)',
            "INSERT INTO `p` VALUES ('a;\nb'),('it\\'s; -- text'),(\"x\"\"y;\")",
            "CREATE TRIGGER t BEFORE INSERT ON p FOR EACH ROW BEGIN SET NEW.d = 'z'; END",
            "INSERT INTO `p` VALUES ('/* kept */')",
        ], SqlStatementSplitter::split($sql));
    }

    public function test_recovery_script_uses_the_same_splitter(): void
    {
        $class = (string) file_get_contents(app_path('Domain/Platform/Upgrade/SqlStatementSplitter.php'));
        $recovery = (string) file_get_contents(public_path('wento-recovery.php'));
        preg_match('/public static function split\(string \$sql\): array\n    \{\n(.*?)\n    \}\n\}/s', $class, $a);
        preg_match('/function wento_recovery_split_sql\(string \$sql\): array\n\{\n(.*?)\n\}\n/s', $recovery, $b);
        $normalize = fn (string $code): string => preg_replace('/\s+/', ' ', trim($code));

        $this->assertNotEmpty($a[1] ?? '');
        $this->assertSame($normalize($a[1]), $normalize($b[1] ?? ''), 'public/wento-recovery.php must keep the same SQL splitter as SqlStatementSplitter.');
        $this->assertStringNotContainsString("preg_split('/;\\s*\\n/'", $recovery);
    }

    public function test_imported_orders_get_a_store_and_only_a_customer_of_that_store(): void
    {
        $this->seed();
        $storeId = app(StoreContext::class)->requireId();
        $own = Customer::factory()->create(['store_id' => $storeId]);
        // An id this shop cannot see (another store, or no such customer) is dropped.
        $unknownId = (int) Customer::withoutGlobalScopes()->max('id') + 50;

        $api = new ModuleOrdersWrite($this->manifest(['orders.write']));
        $mine = Order::withoutGlobalScopes()->findOrFail($api->createImported(['email' => 'a@example.test', 'number' => 'IMP-1', 'total' => 10, 'customer_id' => $own->id]));
        $foreign = Order::withoutGlobalScopes()->findOrFail($api->createImported(['email' => 'b@example.test', 'number' => 'IMP-2', 'total' => 10, 'customer_id' => $unknownId]));

        $this->assertSame($storeId, (int) $mine->store_id);
        $this->assertSame($own->id, (int) $mine->customer_id);
        $this->assertSame($storeId, (int) $foreign->store_id);
        $this->assertNull($foreign->customer_id);
    }

    public function test_install_schema_has_no_doubled_prefix_and_test_schema_has_extension_tables(): void
    {
        $mysql = (string) file_get_contents(database_path('schema/mysql-schema.sql'));
        $this->assertStringNotContainsString('__DB_PREFIX____DB_PREFIX__', $mysql);
        $this->assertStringContainsString('`__DB_PREFIX__wento_platform_meta`', $mysql);

        foreach (['extension_migrations', 'extension_meta', 'themes'] as $table) {
            $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable($table), "$table is missing from the test schema.");
        }
    }

    /**
     * @param  list<string>  $capabilities
     */
    protected function manifest(array $capabilities): PluginManifest
    {
        $dir = storage_path('framework/testing/'.uniqid('core5_', true));
        mkdir($dir, 0777, true);

        return PluginManifest::fromArray([
            'vendor' => 'acme',
            'name' => 'importer',
            'display_name' => 'Importer',
            'version' => '1.0.0',
            'author' => 'test',
            'type' => 'safe',
            'description' => 'test',
            'capabilities' => $capabilities,
        ], $dir, false);
    }
}
