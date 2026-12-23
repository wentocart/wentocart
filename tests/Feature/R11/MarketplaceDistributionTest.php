<?php

namespace Tests\Feature\R11;

use App\Domain\Catalog\Models\Attachment;
use App\Domain\Catalog\Models\Product;
use App\Domain\Plugin\BundledPaymentExtensions;
use App\Domain\Plugin\Distribution\ExtensionDistribution;
use App\Domain\Plugin\MarketplaceUpdateChannel;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use ZipArchive;

class MarketplaceDistributionTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://marketplace.test';

    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'wento.marketplace.url' => self::BASE,
            'wento.marketplace.connected' => true,
            'wento.marketplace.browse' => true,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    // ------------------------------------------------- MarketplaceUpdateChannel

    public function test_remote_catalog_drops_invalid_rows_and_cleans_fields(): void
    {
        Http::fake([
            self::BASE.'/api/v1/extensions/catalog' => Http::response(['items' => [
                ['vendor' => 'Acme', 'name' => 'Good-One', 'version' => '1.2.3', 'display_name' => '<b>Good</b>', 'free' => true, 'sha256' => str_repeat('A', 64), 'product_id' => '7'],
                ['vendor' => 'acme', 'name' => 'no-version'],
                ['vendor' => '../etc', 'name' => 'passwd', 'version' => '1.0.0'],
                ['vendor' => 'acme', 'name' => 'bad-ver', 'version' => '1.0; rm -rf'],
                'not-a-row',
            ]], 200),
        ]);

        $channel = app(MarketplaceUpdateChannel::class);
        $rows = $channel->remoteCatalog();

        $this->assertCount(1, $rows);
        $this->assertSame('acme/good-one', $rows[0]['id']);
        $this->assertSame('Good', $rows[0]['display_name']);
        $this->assertSame(str_repeat('a', 64), $rows[0]['sha256']);
        $this->assertSame(7, $rows[0]['product_id']);
        $this->assertTrue($rows[0]['free']);
        $this->assertSame(['acme/good-one' => '1.2.3'], $channel->latestVersions());
        Http::assertSentCount(1); // cached
    }

    public function test_download_refuses_paid_unknown_and_unchecksummed_extensions(): void
    {
        Http::fake([
            self::BASE.'/api/v1/extensions/catalog' => Http::response(['items' => [
                ['vendor' => 'acme', 'name' => 'paid', 'version' => '1.0.0', 'free' => false, 'sha256' => str_repeat('a', 64)],
                ['vendor' => 'acme', 'name' => 'nosum', 'version' => '1.0.0', 'free' => true],
            ]], 200),
            '*' => Http::response('PK should never be fetched', 200),
        ]);

        $channel = app(MarketplaceUpdateChannel::class);
        $this->assertRefused(fn () => $channel->downloadZip('acme', 'paid'), 'paid extension');
        $this->assertRefused(fn () => $channel->downloadZip('acme', 'unknown'), 'does not offer');
        $this->assertRefused(fn () => $channel->downloadZip('acme', 'nosum'), 'checksum');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/download'));
    }

    public function test_download_refuses_a_non_https_marketplace(): void
    {
        config(['wento.marketplace.url' => 'http://marketplace.example.com']);
        Http::fake();

        $channel = app(MarketplaceUpdateChannel::class);
        $this->assertFalse($channel->connected());
        $this->assertSame([], $channel->remoteCatalog());
        $this->assertRefused(fn () => $channel->downloadZip('acme', 'free'), 'turned off');
        Http::assertNothingSent();

        // Plain http is allowed only for local development hosts.
        config(['wento.marketplace.url' => 'http://marketplace.localhost']);
        $this->assertTrue($channel->connected());
    }

    public function test_download_refuses_a_checksum_mismatch_and_accepts_a_matching_zip(): void
    {
        $zip = $this->makeZip('acme', 'free', '1.0.0');
        $bytes = (string) file_get_contents($zip);

        Http::fake([
            self::BASE.'/api/v1/extensions/catalog' => Http::response(['items' => [
                ['vendor' => 'acme', 'name' => 'free', 'version' => '1.0.0', 'free' => true, 'sha256' => hash('sha256', $bytes)],
                ['vendor' => 'acme', 'name' => 'tampered', 'version' => '1.0.0', 'free' => true, 'sha256' => hash('sha256', 'something else')],
            ]], 200),
            self::BASE.'/api/v1/extensions/acme/free/download' => Http::response($bytes, 200, ['Content-Type' => 'application/zip']),
            self::BASE.'/api/v1/extensions/acme/tampered/download' => Http::response($bytes, 200, ['Content-Type' => 'application/zip']),
        ]);

        $channel = app(MarketplaceUpdateChannel::class);
        $this->assertRefused(fn () => $channel->downloadZip('acme', 'tampered'), 'does not match');

        $file = $channel->downloadZip('acme', 'free');
        $this->tmpFiles[] = $file->getPathname();
        $this->assertSame('acme-free.zip', $file->getClientOriginalName());
        $this->assertSame(hash('sha256', $bytes), hash_file('sha256', $file->getPathname()));
    }

    // --------------------------------------------------- ExtensionDistribution

    public function test_distribution_api_is_404_when_turned_off(): void
    {
        config(['wento.marketplace.distribute' => false]);

        $this->getJson('/api/v1/extensions/catalog')->assertNotFound();
        $this->getJson('/api/v1/extensions/versions')->assertNotFound();
        $this->get('/api/v1/extensions/acme/free/download')->assertNotFound();
    }

    public function test_free_and_paid_extension_products_are_listed_and_only_free_downloads(): void
    {
        config(['wento.marketplace.distribute' => true]);
        Storage::fake('local');

        $free = $this->extensionProduct('simple', 'acme', 'freebie', '1.0.0', 'document');
        $paid = $this->extensionProduct('virtual', 'acme', 'premium', '2.0.0', 'paid', 49);
        // A zip without app.json is not an extension.
        $this->productWithZip('simple', null);

        $items = $this->getJson('/api/v1/extensions/catalog')->assertOk()->json('items');
        $this->assertSame(['acme/freebie', 'acme/premium'], array_column($items, 'id'));

        [$freeRow, $paidRow] = $items;
        $this->assertTrue($freeRow['free']);
        $this->assertSame($free['sha256'], $freeRow['sha256']);
        $this->assertSame($free['product']->id, $freeRow['product_id']);
        $this->assertArrayNotHasKey('attachment_id', $freeRow);
        $this->assertFalse($paidRow['free']);
        $this->assertNull($paidRow['sha256'], 'Paid zips publish no checksum');
        $this->assertSame(49.0, (float) $paidRow['price']);

        $this->getJson('/api/v1/extensions/versions')->assertOk()
            ->assertJsonPath('versions', ['acme/freebie' => '1.0.0', 'acme/premium' => '2.0.0']);

        $this->getJson('/api/v1/extensions/acme/premium/download')
            ->assertStatus(402)
            ->assertJsonPath('product_url', $paidRow['product_url']);
        $this->getJson('/api/v1/extensions/acme/missing/download')->assertNotFound();

        $response = $this->get('/api/v1/extensions/acme/freebie/download')->assertOk();
        $this->assertSame($free['sha256'], $response->headers->get('X-Content-SHA256'));
        $this->assertSame('1.0.0', $response->headers->get('X-Extension-Version'));
        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $this->assertSame($free['sha256'], hash_file('sha256', $response->baseResponse->getFile()->getPathname()));
    }

    public function test_newest_version_wins_and_disabled_products_are_hidden(): void
    {
        config(['wento.marketplace.distribute' => true]);
        Storage::fake('local');

        $this->extensionProduct('simple', 'acme', 'multi', '1.2.0', 'document');
        $newest = $this->extensionProduct('simple', 'acme', 'multi', '1.10.0', 'document');
        $this->extensionProduct('simple', 'acme', 'multi', '1.9.9', 'document');
        $hidden = $this->extensionProduct('simple', 'acme', 'hidden', '1.0.0', 'document');
        $hidden['product']->forceFill(['is_enabled' => false])->save();
        app(ExtensionDistribution::class)->forget();

        $catalog = app(ExtensionDistribution::class)->catalog();
        $this->assertCount(1, $catalog);
        $this->assertSame('1.10.0', $catalog[0]['version']);
        $this->assertSame($newest['product']->id, $catalog[0]['product_id']);
        $this->assertSame($newest['sha256'], $catalog[0]['sha256']);
    }

    // ------------------------------------------------------- Browse controller

    public function test_browse_marks_remote_id_only_for_free_entries_and_offers_newer_versions(): void
    {
        $this->seed();
        app(BundledPaymentExtensions::class)->installAll(); // weblytic/wtsstripe 1.1.0 installed
        $installed = (string) \App\Domain\Plugin\Models\InstalledPlugin::query()->where('name', 'wtsstripe')->value('version');

        Http::fake([
            self::BASE.'/api/v1/extensions/catalog' => Http::response(['items' => [
                ['vendor' => 'acme', 'name' => 'free-remote', 'version' => '1.0.0', 'free' => true, 'sha256' => str_repeat('a', 64), 'product_id' => 11],
                ['vendor' => 'acme', 'name' => 'paid-remote', 'version' => '1.0.0', 'free' => false, 'product_id' => 12],
                ['vendor' => 'weblytic', 'name' => 'wtsstripe', 'version' => '9.9.0', 'free' => true, 'sha256' => str_repeat('b', 64), 'product_id' => 13],
                ['vendor' => 'weblytic', 'name' => 'wtspaypal', 'version' => '0.1.0', 'free' => true, 'sha256' => str_repeat('c', 64), 'product_id' => 14],
            ]], 200),
            self::BASE.'/api/v1/store/categories*' => Http::response([], 200),
            self::BASE.'/api/v1/store/products*' => Http::response([
                ['id' => 11, 'sku' => 'free-remote', 'name' => 'Free remote'],
                ['id' => 12, 'sku' => 'paid-remote', 'name' => 'Paid remote', 'price' => 20],
                ['id' => 13, 'sku' => 'wtsstripe', 'name' => 'Stripe'],
                ['id' => 14, 'sku' => 'wtspaypal', 'name' => 'PayPal'],
            ], 200),
        ]);

        $admin = Admin::query()->orderBy('id')->firstOrFail();
        $this->assertTrue($admin->isSuperAdmin());
        $items = collect($this->actingAs($admin, 'admin')->getJson('/admin/extensions/marketplace')
            ->assertOk()
            ->assertJsonPath('one_click', true)
            ->json('items'))->keyBy('sku');

        $this->assertSame('acme/free-remote', $items['free-remote']['remote_id']);
        $this->assertNull($items['free-remote']['update_version']);
        $this->assertNull($items['paid-remote']['remote_id'], 'Paid entries are never one-click');
        $this->assertSame('1.0.0', $items['paid-remote']['remote_version']);

        $this->assertTrue($items['wtsstripe']['installed']);
        $this->assertNull($items['wtsstripe']['remote_id']);
        $this->assertSame($installed, $items['wtsstripe']['installed_version']);
        $this->assertSame('9.9.0', $items['wtsstripe']['update_version']);
        $this->assertTrue($items['wtspaypal']['installed']);
        $this->assertNull($items['wtspaypal']['update_version'], 'An older remote is not an update');
    }

    // ----------------------------------------------------------------- helpers

    private function assertRefused(callable $fn, string $needle): void
    {
        try {
            $fn();
            $this->fail('Expected the download to be refused ('.$needle.').');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($needle, (string) collect($e->errors())->flatten()->first());
        }
    }

    private function makeZip(?string $vendor, string $name, string $version): string
    {
        $base = tempnam(sys_get_temp_dir(), 'r11zip');
        @unlink($base);
        $path = $base.'.zip';
        $this->tmpFiles[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($vendor !== null) {
            $zip->addFromString($name.'/app.json', json_encode([
                'vendor' => $vendor, 'name' => $name, 'version' => $version,
                'display_name' => ucfirst($name), 'type' => 'safe', 'description' => 'Test extension',
            ]));
        }
        $zip->addFromString($name.'/README.txt', 'hello '.$version);
        $zip->close();

        return $path;
    }

    /** @return array{product: Product, sha256: string} */
    private function extensionProduct(string $type, string $vendor, string $name, string $version, string $role, float $price = 0): array
    {
        return $this->productWithZip($type, [$vendor, $name, $version], $role, $price);
    }

    /** @return array{product: Product, sha256: string} */
    private function productWithZip(string $type, ?array $manifest, string $role = 'document', float $price = 0): array
    {
        [$vendor, $name, $version] = $manifest ?? [null, 'plainzip', '1.0.0'];
        $local = $this->makeZip($vendor, $name, $version);
        $stored = 'attachments/'.uniqid('ext_', true).'.zip';
        Storage::disk('local')->put($stored, (string) file_get_contents($local));

        $product = Product::query()->create([
            'type' => $type,
            'sku' => 'EXT-'.uniqid(),
            'price' => $price,
            'manage_stock' => false,
            'is_enabled' => true,
        ]);
        $attachment = Attachment::query()->create([
            'name' => $name,
            'original_filename' => $name.'-'.$version.'.zip',
            'stored_filename' => basename($stored),
            'storage_path' => $stored,
            'disk' => 'local',
            'mime_type' => 'application/zip',
            'file_size' => filesize($local),
        ]);
        $product->attachments()->attach($attachment->id, ['role' => $role]);

        return ['product' => $product, 'sha256' => hash_file('sha256', $local)];
    }
}
