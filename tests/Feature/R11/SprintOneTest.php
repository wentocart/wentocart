<?php

namespace Tests\Feature\R11;

use App\Domain\Catalog\Services\ResponsiveImages;
use App\Domain\Customer\Models\Customer;
use App\Domain\Customer\Services\CustomerService;
use App\Domain\Marketing\Support\StorefrontQuietPages;
use App\Domain\Plugin\MarketplaceCatalogClient;
use App\Http\Controllers\Admin\OrderController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SprintOneTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://marketplace.test';

    private ?string $imageDir = null;

    protected function tearDown(): void
    {
        if ($this->imageDir !== null) {
            File::deleteDirectory($this->imageDir);
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------ quiet pages

    public function test_cart_checkout_account_and_order_paths_are_quiet(): void
    {
        foreach (['/cart', '/checkout', '/checkout/payment', '/account', '/account/orders/12', '/order/1001', '/order-status', '/login', '/reset-password/abc', '/CART/', '/checkout?step=2', '/cart#top'] as $path) {
            $this->assertTrue(StorefrontQuietPages::isQuiet($path), $path.' should be quiet');
        }
    }

    public function test_shopping_pages_and_lookalike_prefixes_are_not_quiet(): void
    {
        foreach (['/', '', '/orders', '/carts', '/cartoon-hats', '/accountancy', '/p/1-shirt', '/category/shoes', '/checkouts'] as $path) {
            $this->assertFalse(StorefrontQuietPages::isQuiet($path), $path.' must allow marketing');
        }
    }

    public function test_extra_quiet_paths_from_config_are_normalised_and_unsafe_ones_dropped(): void
    {
        config(['wento.storefront.marketing_quiet_paths' => ['Gift-Wrap/', '/', '<script>', 42, '/cart']]);

        $prefixes = StorefrontQuietPages::prefixes();
        $this->assertContains('/gift-wrap', $prefixes);
        $this->assertNotContains('/', $prefixes);
        $this->assertSame(1, count(array_keys($prefixes, '/cart', true)), 'Duplicates are removed');
        foreach ($prefixes as $prefix) {
            $this->assertMatchesRegularExpression('#^/[a-z0-9/_-]+$#', $prefix);
        }
        $this->assertTrue(StorefrontQuietPages::isQuiet('/gift-wrap/step-1'));
    }

    // ------------------------------------------------------- responsive images

    public function test_responsive_images_writes_webp_variants_and_manifest_for_a_png(): void
    {
        if (! function_exists('imagecreatetruecolor') || ! function_exists('imagewebp')) {
            $this->markTestSkipped('GD with WebP support is not available.');
        }

        $this->imageDir = storage_path('framework/testing/r11-img-'.uniqid());
        File::ensureDirectoryExists($this->imageDir);
        $png = $this->imageDir.'/banner.png';
        $img = imagecreatetruecolor(700, 350);
        imagefilledrectangle($img, 0, 0, 350, 350, imagecolorallocate($img, 200, 30, 30));
        imagefilledrectangle($img, 350, 0, 700, 350, imagecolorallocate($img, 30, 30, 200));
        imagepng($img, $png);
        imagedestroy($img);

        $images = app(ResponsiveImages::class);
        $manifest = $images->generateFile($png);

        $this->assertIsArray($manifest);
        $this->assertSame('banner.png', $manifest['source']);
        $this->assertSame(700, $manifest['width']);
        $this->assertSame(350, $manifest['height']);
        $this->assertSame(filesize($png), $manifest['bytes']);
        // Every ladder step below the source width, plus the source width itself; never upscaled.
        $this->assertSame([320, 640, 700], $manifest['widths']);

        foreach ($manifest['widths'] as $width) {
            $file = ResponsiveImages::variantPath($png, $width);
            $this->assertFileExists($file);
            $this->assertSame('RIFF', substr((string) file_get_contents($file), 0, 4));
            $this->assertSame('WEBP', substr((string) file_get_contents($file), 8, 4));
            $this->assertSame($width, getimagesize($file)[0]);
        }
        $this->assertFileDoesNotExist(ResponsiveImages::variantPath($png, 1280));

        $json = json_decode((string) file_get_contents(ResponsiveImages::manifestPath($png)), true);
        $this->assertSame($manifest, $json);
        $this->assertStringEndsWith('banner.variants.json', ResponsiveImages::manifestPath($png));

        // Idempotent: unchanged source → same manifest, variants untouched.
        $mtime = filemtime(ResponsiveImages::variantPath($png, 320));
        clearstatcache();
        $this->assertSame($manifest, $images->generateFile($png));
        $this->assertSame($mtime, filemtime(ResponsiveImages::variantPath($png, 320)));
    }

    public function test_responsive_images_refuses_non_images(): void
    {
        $this->imageDir = storage_path('framework/testing/r11-img-'.uniqid());
        File::ensureDirectoryExists($this->imageDir);
        $fake = $this->imageDir.'/evil.png';
        file_put_contents($fake, '<?php echo 1;');

        $this->assertNull(app(ResponsiveImages::class)->generateFile($fake));
        $this->assertFileDoesNotExist(ResponsiveImages::manifestPath($fake));
        $this->assertNull(app(ResponsiveImages::class)->generatePublic('../.env'));
    }

    // ---------------------------------------------------- marketplace catalog

    public function test_marketplace_browse_normalises_products_and_caches_the_listing(): void
    {
        config(['wento.marketplace.url' => self::BASE, 'wento.marketplace.browse' => true]);
        Cache::flush();
        Http::fake([
            self::BASE.'/api/v1/store/categories*' => Http::response([
                ['id' => 60, 'status' => 1, 'translation' => ['name' => 'Extensions', 'slug' => 'extensions'], 'children' => [['id' => 67]]],
                ['id' => 67, 'status' => 1, 'translation' => ['name' => 'Payments', 'slug' => 'payment'], 'children' => []],
                ['id' => 68, 'status' => 0, 'translation' => ['name' => 'Hidden', 'slug' => 'hidden']],
            ], 200),
            self::BASE.'/api/v1/store/products*' => Http::response([
                ['id' => 151, 'sku' => 'WtsStripe', 'name' => '<b>Stripe</b> &amp; wallets', 'slug' => 'stripe-all-in-one', 'price' => 49, 'specialPrice' => 39, 'formattedPrice' => '$39.00', 'baseImageUrl' => 'javascript:alert(1)'],
                ['id' => 152, 'sku' => 'free-one', 'name' => 'Free one', 'price' => 0, 'baseImageUrl' => 'https://cdn.marketplace.test/a.webp'],
                ['id' => 153, 'sku' => 'off', 'name' => 'Disabled', 'status' => false],
                ['id' => '154', 'sku' => 'string-id', 'name' => 'Bad id'],
                ['id' => 155, 'sku' => 'bad sku!', 'name' => 'Bad sku'],
            ], 200, ['X-Total-Count' => '2']),
        ]);

        $client = app(MarketplaceCatalogClient::class);
        $result = $client->browse('stripe', 67);

        $this->assertTrue($result['ok']);
        $this->assertSame([['id' => 67, 'name' => 'Payments', 'slug' => 'payment']], $result['categories']);
        $this->assertCount(2, $result['items']);

        [$stripe, $free] = $result['items'];
        $this->assertSame('wtsstripe', $stripe['sku']);
        $this->assertSame('Stripe & wallets', $stripe['name']);
        $this->assertSame(39.0, $stripe['price']);
        $this->assertFalse($stripe['free']);
        $this->assertSame('$39.00', $stripe['price_label']);
        $this->assertNull($stripe['image']);
        $this->assertSame(self::BASE.'/151-stripe-all-in-one', $stripe['url']);
        $this->assertSame('Payments', $stripe['category']);
        $this->assertSame('extension', $stripe['kind']);
        $this->assertTrue($free['free']);
        $this->assertNull($free['price_label']);
        $this->assertSame('https://cdn.marketplace.test/a.webp', $free['image']);
        $this->assertSame(self::BASE.'/', $free['url']);

        $sent = count(Http::recorded());
        $this->assertSame($result, $client->browse('stripe', 67), 'Cached result is identical');
        $this->assertSame($sent, count(Http::recorded()), 'Second browse makes no request');
    }

    public function test_marketplace_failure_is_remembered_briefly_then_retried(): void
    {
        config(['wento.marketplace.url' => self::BASE, 'wento.marketplace.browse' => true]);
        Cache::flush();
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('offline');
        });

        $client = app(MarketplaceCatalogClient::class);
        $this->assertFalse($client->browse()['ok']);
        $calls = $attempts;
        $this->assertGreaterThan(0, $calls);

        $this->assertFalse($client->browse()['ok']);
        $this->assertSame($calls, $attempts, 'Failure is cached: no second round of requests');

        // Still inside the 120s failure TTL.
        $this->travel(100)->seconds();
        $client->browse();
        $this->assertSame($calls, $attempts);

        // After the failure TTL the client asks again.
        $this->travel(30)->seconds();
        $this->assertFalse($client->browse()['ok']);
        $this->assertGreaterThan($calls, $attempts);
    }

    public function test_marketplace_browse_off_or_unsafe_url_sends_nothing(): void
    {
        Http::fake();
        config(['wento.marketplace.url' => 'ftp://marketplace.test', 'wento.marketplace.browse' => true]);
        $this->assertFalse(app(MarketplaceCatalogClient::class)->enabled());
        $this->assertFalse(app(MarketplaceCatalogClient::class)->browse()['ok']);

        config(['wento.marketplace.url' => self::BASE, 'wento.marketplace.browse' => false]);
        $this->assertFalse(app(MarketplaceCatalogClient::class)->browse()['ok']);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------ KPIs

    public function test_kpi_trends_are_null_without_a_previous_period_and_numbers_with_one(): void
    {
        $this->seed();
        Cache::flush();
        foreach (['a', 'b'] as $tag) {
            Customer::query()->forceCreate([
                'name' => 'Kpi '.$tag,
                'email' => 'kpi-'.$tag.'-'.uniqid().'@example.test',
                'password' => bcrypt('Secret123!'),
                'is_enabled' => true,
            ]);
        }
        Customer::query()->update(['created_at' => now()->subDays(3)]);

        $stats = app(CustomerService::class)->stats();
        $this->assertGreaterThan(0, $stats['total']);
        $this->assertNull($stats['total_trend']);
        $this->assertNull($stats['new_trend']);
        $this->assertNull($stats['active_trend']);

        // Orders: none at all → every trend null.
        \App\Domain\Order\Models\Order::query()->delete();
        $orderStats = (fn () => $this->orderStats())->call(app(OrderController::class));
        $this->assertSame(0, $orderStats['total']);
        foreach (['total_trend', 'new_trend', 'pending_trend', 'paid_trend', 'aov_trend'] as $key) {
            $this->assertArrayHasKey($key, $orderStats);
            $this->assertNull($orderStats[$key], $key);
        }

        // A previous period exists → a real percentage (here unchanged: 0.0).
        Customer::query()->update(['created_at' => now()->subDays(45)]);
        Cache::flush();
        $stats = app(CustomerService::class)->stats();
        $this->assertSame(0.0, $stats['total_trend']);
    }
}
