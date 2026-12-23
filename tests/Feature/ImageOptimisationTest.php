<?php

namespace Tests\Feature;

use App\Domain\Catalog\MerchantProductCatalog;
use App\Domain\Catalog\MerchantStoreBuilder;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\UrlRewrite;
use App\Domain\Catalog\Services\ProductService;
use App\Domain\Catalog\Services\ResponsiveImages;
use App\Domain\Theme\ThemeResolver;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImageOptimisationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('imagewebp')) {
            $this->markTestSkipped('GD WebP support is required.');
        }
        ResponsiveImages::flushMemo();
    }

    protected function tearDown(): void
    {
        ResponsiveImages::flushMemo();
        parent::tearDown();
    }

    private function png(int $w, int $h, bool $alpha = false): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 20, 120, 200, $alpha ? 127 : 0));
        imagefilledrectangle($img, (int) ($w / 4), (int) ($h / 4), (int) ($w / 2), (int) ($h / 2), imagecolorallocatealpha($img, 240, 80, 20, 0));
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    /** Landscape JPEG carrying EXIF Orientation=6 ("rotate 90° clockwise to view"). */
    private function rotatedJpeg(int $w, int $h): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 30, 30));
        ob_start();
        imagejpeg($img, null, 90);
        $jpeg = (string) ob_get_clean();

        $tiff = 'II*'."\0".pack('V', 8)
            .pack('v', 1)
            .pack('v', 0x0112).pack('v', 3).pack('V', 1).pack('v', 6)."\0\0"
            .pack('V', 0);
        $app1 = 'Exif'."\0\0".$tiff;

        return "\xFF\xD8\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpeg, 2);
    }

    public function test_generate_writes_webp_widths_without_upscaling_and_keeps_original(): void
    {
        Storage::fake('public');
        $disk = Storage::disk('public');
        $disk->put('catalog/products/1/big.png', $this->png(1500, 1000));

        $manifest = app(ResponsiveImages::class)->generate('catalog/products/1/big.png');

        $this->assertNotNull($manifest);
        $this->assertSame([320, 640, 1280, 1500], $manifest['widths']);
        $this->assertSame(1500, $manifest['width']);
        $this->assertSame(1000, $manifest['height']);
        foreach ([320, 640, 1280, 1500] as $width) {
            $bytes = $disk->get('catalog/products/1/big-w'.$width.'.webp');
            $size = getimagesizefromstring($bytes);
            $this->assertSame('image/webp', $size['mime']);
            $this->assertSame($width, $size[0]);
        }
        $this->assertFalse($disk->exists('catalog/products/1/big-w1920.webp'), 'Never upscale past the source width.');
        $this->assertSame($this->png(1500, 1000), $disk->get('catalog/products/1/big.png'), 'Original stays for zoom / download.');

        // Small source: only a same-size WebP, no larger copies.
        $disk->put('catalog/products/1/small.png', $this->png(200, 100));
        $small = app(ResponsiveImages::class)->generate('catalog/products/1/small.png');
        $this->assertSame([200], $small['widths']);
    }

    public function test_generate_is_idempotent_and_force_rebuilds(): void
    {
        Storage::fake('public');
        $disk = Storage::disk('public');
        $disk->put('catalog/a.png', $this->png(700, 700));
        $images = app(ResponsiveImages::class);

        $images->generate('catalog/a.png');
        $disk->put('catalog/a-w640.webp', 'sentinel');
        $images->generate('catalog/a.png');
        $this->assertSame('sentinel', $disk->get('catalog/a-w640.webp'), 'Up-to-date copies are not rewritten.');

        $images->generate('catalog/a.png', true);
        $this->assertNotSame('sentinel', $disk->get('catalog/a-w640.webp'));

        // A changed original (different size on disk) is picked up without --force.
        $disk->put('catalog/a.png', $this->png(500, 500));
        $manifest = $images->generate('catalog/a.png');
        $this->assertSame([320, 500], $manifest['widths']);
        $this->assertFalse($disk->exists('catalog/a-w640.webp'), 'Stale wider copy removed.');
    }

    public function test_transparency_survives_and_exif_orientation_is_applied_and_stripped(): void
    {
        Storage::fake('public');
        $disk = Storage::disk('public');
        $images = app(ResponsiveImages::class);

        $disk->put('catalog/logo.png', $this->png(800, 400, true));
        $images->generate('catalog/logo.png');
        $copy = imagecreatefromstring($disk->get('catalog/logo-w320.webp'));
        $alpha = (imagecolorat($copy, 2, 2) >> 24) & 0x7F;
        $this->assertGreaterThan(100, $alpha, 'Transparent corner stays transparent in the WebP copy.');

        $disk->put('catalog/photo.jpg', $this->rotatedJpeg(800, 400));
        $manifest = $images->generate('catalog/photo.jpg');
        $this->assertSame(400, $manifest['width'], 'EXIF orientation 6 turns a landscape file into a portrait photo.');
        $this->assertSame(800, $manifest['height']);
        $webp = $disk->get('catalog/photo-w320.webp');
        $this->assertSame([320, 640], array_slice(getimagesizefromstring($webp), 0, 2));
        $this->assertStringNotContainsString('Exif', $webp, 'Copies carry no camera metadata.');
    }

    public function test_missing_copies_fall_back_to_original_and_are_made_after_the_response(): void
    {
        Storage::fake('public');
        $disk = Storage::disk('public');
        $disk->put('catalog/late.png', $this->png(900, 600));
        $images = app(ResponsiveImages::class);

        $this->assertNull($images->present('catalog/late.png'), 'No copies yet: callers keep the original URL.');
        $this->assertFalse($disk->exists('catalog/late.variants.json'));

        app()->terminate();
        ResponsiveImages::flushMemo();

        $this->assertTrue($disk->exists('catalog/late.variants.json'), 'Lazy job ran after the response.');
        $present = $images->present('catalog/late.png');
        $this->assertSame(900, $present['width']);
        $this->assertSame(600, $present['height']);
        $this->assertStringContainsString('/storage/catalog/late-w320.webp 320w', $present['srcset']);
        $this->assertStringContainsString('/storage/catalog/late-w900.webp 900w', $present['srcset']);
        $this->assertStringEndsWith('late-w640.webp', $present['src']);

        $this->assertNull($images->present('https://cdn.example.test/x.png'));
        $this->assertNull($images->present('catalog/does-not-exist.png'));
    }

    public function test_product_upload_creates_copies_and_api_adds_fields_without_removing_old_ones(): void
    {
        Storage::fake('public');
        $this->seed();

        $product = Product::query()->where('is_enabled', true)->first();
        $this->assertNotNull($product);
        $image = app(ProductService::class)->storeImage(
            $product,
            UploadedFile::fake()->createWithContent('photo.png', $this->png(1400, 1400)),
            'Front',
            true
        );
        $this->assertTrue(Storage::disk('public')->exists(ResponsiveImages::manifestPath($image->path)));
        ResponsiveImages::flushMemo();

        $slug = $product->translation('en')?->slug;
        $json = $this->getJson('/api/v1/catalog/product/'.$slug)->assertOk()->json('product');

        // Existing fields headless clients rely on are still present.
        $this->assertArrayHasKey('cover', $json);
        $this->assertNotEmpty($json['cover_url']);
        $row = collect($json['images'])->firstWhere('id', $image->id);
        foreach (['path', 'src', 'src_url', 'large', 'large_url', 'alt', 'position'] as $key) {
            $this->assertArrayHasKey($key, $row);
        }
        // New, additive fields.
        $this->assertSame(1400, $json['cover_image']['width']);
        $this->assertStringContainsString('-w640.webp 640w', $json['cover_image']['srcset']);
        $this->assertStringEndsWith('-w1280.webp', explode(' ', trim(explode(',', $row['responsive']['srcset'])[2]))[0]);
        $this->assertStringEndsWith($image->path, $row['zoom_url']);

        app(ProductService::class)->deleteImage($product->fresh(), $image);
        Storage::disk('public')->assertMissing(ResponsiveImages::variantPath($image->path, 640));
        Storage::disk('public')->assertMissing(ResponsiveImages::manifestPath($image->path));
    }

    public function test_product_page_preloads_main_image_with_srcset_and_drops_og_preload(): void
    {
        Storage::fake('public');
        $this->seed();
        $product = Product::query()->where('is_enabled', true)->first();
        $path = 'catalog/products/'.$product->id.'/main.png';
        Storage::disk('public')->put($path, $this->png(1200, 1200));
        app(ResponsiveImages::class)->generate($path);
        $product->images()->delete();
        ProductImage::query()->create(['product_id' => $product->id, 'path' => $path, 'position' => 1]);
        $product->update(['cover_path' => $path]);
        $slug = $product->translation('en')?->slug;
        UrlRewrite::query()->updateOrCreate(
            ['entity_type' => 'product', 'entity_id' => $product->id, 'language_code' => 'en'],
            ['request_path' => $slug]
        );

        $html = $this->get('/'.$slug)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<link rel="preload" as="image" href="[^"]*main-w640\.webp" imagesrcset="[^"]*main-w320\.webp 320w#', $html);
        $this->assertStringContainsString('imagesizes="(min-width: 1024px) 50vw, 100vw"', $html);
        $this->assertStringContainsString('fetchpriority="high"', $html);
        $this->assertDoesNotMatchRegularExpression('#rel="preload" as="image" href="[^"]*main\.png"#', $html);
        // og:image uses a light copy (1280 px wide at most), not the full original.
        $this->assertMatchesRegularExpression('#property="og:image" content="[^"]*main-(w\d+|large)\.webp"#', $html);
    }

    public function test_optimize_command_backfills_existing_images_idempotently(): void
    {
        Storage::fake('public');
        $disk = Storage::disk('public');
        $disk->put('catalog/products/9/old.jpg', (function () {
            $img = imagecreatetruecolor(1000, 800);
            ob_start();
            imagejpeg($img, null, 95);

            return (string) ob_get_clean();
        })());
        $disk->put('theme-media/1/hero/banner.png', $this->png(1800, 600));
        $disk->put('catalog/products/9/old-home.webp', 'legacy sized copy — not a source');

        $this->artisan('wento:images:optimize')
            ->expectsOutputToContain('Media: 2 images, 2 with srcset copies')
            ->assertSuccessful();

        $this->assertTrue($disk->exists('catalog/products/9/old-w640.webp'));
        $this->assertTrue($disk->exists('theme-media/1/hero/banner-w1280.webp'));
        $this->assertFalse($disk->exists('catalog/products/9/old-home-w320.webp'));

        $disk->put('catalog/products/9/old-w640.webp', 'sentinel');
        $this->artisan('wento:images:optimize')->assertSuccessful();
        $this->assertSame('sentinel', $disk->get('catalog/products/9/old-w640.webp'), 'Second run changes nothing.');
    }

    public function test_bundled_theme_art_ships_as_light_webp_with_srcset_copies(): void
    {
        $root = base_path(MerchantStoreBuilder::ASSET_ROOT);
        foreach (['banners', 'products', 'categories', 'promo', 'home', 'home/hero/layout-1'] as $dir) {
            $this->assertSame([], glob($root.'/'.$dir.'/*.png') ?: [], $dir.' should ship WebP masters, not PNG photos');
        }

        $masters = array_filter(
            glob($root.'/{banners,products,categories,promo,home,home/hero/layout-1,home/hero/layout-2}/*.webp', GLOB_BRACE) ?: [],
            fn ($file) => ! preg_match('/-w\d+\.webp$/', $file)
        );
        $this->assertGreaterThanOrEqual(75, count($masters));
        foreach ($masters as $master) {
            $this->assertLessThan(450 * 1024, filesize($master), basename($master).' is too heavy for a storefront image');
            $manifest = json_decode((string) file_get_contents(ResponsiveImages::manifestPath($master)), true);
            $this->assertIsArray($manifest, basename($master).' is missing its srcset manifest');
            $this->assertSame(basename($master), $manifest['source']);
            foreach ($manifest['widths'] as $width) {
                $this->assertFileExists(ResponsiveImages::variantPath($master, $width));
            }
            $public = public_path(substr($master, strlen(base_path()) + 1));
            $this->assertFileExists($public, 'public/ copy of '.basename($master));
        }

        foreach (MerchantProductCatalog::products() as $def) {
            $this->assertFileExists($root.'/products/'.$def['file']);
        }
        foreach (MerchantProductCatalog::categories() as $row) {
            if (! empty($row['image'])) {
                $this->assertFileExists($root.'/'.$row['image']);
            }
        }
    }

    public function test_legacy_png_theme_urls_resolve_to_webp(): void
    {
        $legacy = '/themes/classic/assets/merchant/banners/9.png';
        $this->assertSame(
            '/themes/classic/assets/merchant/banners/9.webp',
            ResponsiveImages::upgradeLegacyUrls($legacy)
        );
        $this->assertSame(
            ['a' => ['image_url' => '/themes/classic/assets/merchant/home/hero/layout-1/slide-1.webp?v=4']],
            ResponsiveImages::upgradeLegacyUrls(['a' => ['image_url' => '/themes/classic/assets/merchant/home/hero/layout-1/slide-1.png?v=4']])
        );
        $this->assertSame('/themes/classic/assets/merchant/ui/logo.png', ResponsiveImages::upgradeLegacyUrls('/themes/classic/assets/merchant/ui/logo.png'));

        $this->get($legacy)->assertStatus(301)->assertRedirect('/themes/classic/assets/merchant/banners/9.webp');

        $meta = app(ResponsiveImages::class)->presentUrl($legacy);
        $this->assertSame(1533, $meta['width']);
        $this->assertStringContainsString('/themes/classic/assets/merchant/banners/9-w640.webp 640w', $meta['srcset']);
    }

    public function test_theme_boot_payload_maps_setting_images_to_srcset(): void
    {
        $this->seed();
        $payload = app(ThemeResolver::class)->bootPayload();
        $images = (array) $payload['images'];

        $hero = $payload['settings']['home']['hero'] ?? [];
        $firstSlide = $hero['columns'][0]['slides'][0]['image_url'] ?? ($hero['slides'][0]['image_url'] ?? null);
        $this->assertNotNull($firstSlide);
        $this->assertStringEndsWith('.webp', $firstSlide);
        $this->assertArrayHasKey($firstSlide, $images);
        $this->assertNotEmpty($images[$firstSlide]['srcset']);
        $this->assertGreaterThan(0, $images[$firstSlide]['height']);
    }

    public function test_storefront_components_use_srcset_and_priority_rules(): void
    {
        $hero = (string) file_get_contents(base_path('storefront/src/components/HeroBanner.jsx'));
        $this->assertStringContainsString("priority={i === 0 ? (primary ? 'high' : true) : false}", $hero, 'Only the first slide of the first column is high priority');
        $this->assertStringContainsString('primary={index === 0}', $hero);
        $this->assertStringContainsString('themeImageMeta', $hero);

        $gallery = (string) file_get_contents(base_path('storefront/src/pdp/ProductGallery.jsx'));
        $this->assertStringContainsString("loadingProps('high')", $gallery);
        $this->assertStringContainsString('current.zoom || current.large', $gallery, 'Zoom opens the original');

        $image = (string) file_get_contents(base_path('storefront/src/components/ProductImage.jsx'));
        $this->assertStringContainsString('cover_image', $image);

        $helper = (string) file_get_contents(base_path('storefront/src/lib/responsiveImage.js'));
        $this->assertStringContainsString("loading: 'lazy', decoding: 'async'", $helper);
        $this->assertStringContainsString("fetchPriority: 'high'", $helper);

        $home = (string) file_get_contents(base_path('storefront/src/pages/Home.jsx'));
        $this->assertStringNotContainsString('priority={i < 6}', $home, 'Homepage product shelves load lazily');
    }

    public function test_admin_upload_flow_still_works_with_copies(): void
    {
        Storage::fake('public');
        $this->seed();
        $this->actingAs(Admin::query()->first(), 'admin');
        $product = Product::query()->create(['type' => 'simple', 'sku' => 'IMG-RESP-1', 'price' => 10, 'is_enabled' => true]);

        $this->post('/admin/products/'.$product->id.'/images', [
            'image' => UploadedFile::fake()->image('cover.jpg', 900, 600),
            'cover' => '1',
        ])->assertRedirect();

        $image = ProductImage::query()->where('product_id', $product->id)->firstOrFail();
        Storage::disk('public')->assertExists($image->path);
        Storage::disk('public')->assertExists(ResponsiveImages::variantPath($image->path, 320));
        Storage::disk('public')->assertExists(ResponsiveImages::manifestPath($image->path));
    }
}
