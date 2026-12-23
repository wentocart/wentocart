<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\UrlRedirect;
use App\Domain\Catalog\Models\UrlRewrite;
use App\Domain\Health\HealthAuditor;
use App\Domain\Health\Models\NotFoundPage;
use App\Domain\Health\NotFoundRecorder;
use App\Domain\Installer\Models\ShopUrl;
use App\Domain\Seo\ShopAudit;
use App\Domain\Settings\ShopSetting;
use App\Domain\Store\StoreContext;
use App\Http\Controllers\Storefront\StorefrontController;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Store Health 1.1.0: checks on the live storefront, the 404 log, and no false alarms.
 */
class StoreHealthLiveChecksTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'http://localhost';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config(['app.url' => self::BASE]);
        NotFoundRecorder::reset();
    }

    public function test_live_pages_robots_and_sitemap_are_measured_from_real_responses(): void
    {
        $listed = $this->makeProduct('LIVE-A', 'Listed linen shirt');
        $unlisted = $this->makeProduct('LIVE-B', 'Unlisted wool scarf');
        $listedPath = $this->rewritePath($listed);
        $unlistedPath = $this->rewritePath($unlisted);
        $firstProductPath = UrlRewrite::query()->where('entity_type', 'product')->where('language_code', 'en')
            ->join('products', 'products.id', '=', 'url_rewrites.entity_id')->where('products.is_enabled', true)
            ->orderBy('url_rewrites.id')->value('request_path');

        Http::fake(function (Request $request) use ($listedPath, $firstProductPath) {
            $path = trim((string) parse_url($request->url(), PHP_URL_PATH), '/');
            if ($path === 'robots.txt') {
                return Http::response("User-agent: *\nDisallow: /\n", 200, ['Content-Type' => 'text/plain']);
            }
            if ($path === 'sitemap.xml') {
                return Http::response('<?xml version="1.0"?><urlset><url><loc>'.self::BASE.'/'.$listedPath.'</loc></url></urlset>', 200, ['Content-Type' => 'application/xml']);
            }
            if ($path === trim((string) $firstProductPath, '/')) {
                // Product page: no Product JSON-LD, an image with no alt, a canonical on another site.
                return Http::response($this->html('Listed linen shirt | Shop', 'A shirt.', 'https://elsewhere.example/shirt', '<h1>Shirt</h1><img src="/a.webp">'), 200, ['Content-Type' => 'text/html; charset=utf-8']);
            }

            return Http::response($this->html('Welcome to the test shop', 'Everything for the test shop.', self::BASE.'/'.$path, '<h1>Page</h1><img src="/b.webp" alt="">'), 200, ['Content-Type' => 'text/html; charset=utf-8']);
        });

        $hits = $this->hits();

        $this->assertTrue($hits['live.status']['passed']);
        $this->assertTrue($hits['tech.viewport']['passed'], 'viewport comes from the real home page');
        $this->assertTrue($hits['tech.html_lang']['passed']);
        $this->assertFalse($hits['live.img_alt']['passed']);
        $this->assertFalse($hits['live.canonical']['passed']);
        $this->assertStringContainsString('elsewhere.example', implode(' ', $hits['live.canonical']['samples']));
        $this->assertFalse($hits['seo.missing_product_schema']['passed']);
        $this->assertFalse($hits['tech.robots_blocks']['passed']);
        $this->assertFalse($hits['seo.sitemap_stale']['passed'], 'robots.txt has no Sitemap: line');
        $this->assertTrue($hits['seo.sitemap_unreachable']['passed']);
        $this->assertFalse($hits['seo.sitemap_missing_products']['passed']);
        $this->assertContains('/'.$unlistedPath, $hits['seo.sitemap_missing_products']['samples']);
        $this->assertNotContains('/'.$listedPath, $hits['seo.sitemap_missing_products']['samples']);

        foreach (Http::recorded() as [$request]) {
            $this->assertStringStartsWith(self::BASE.'/', $request->url().'/', 'live checks only call the shop itself');
        }
    }

    public function test_an_unreachable_storefront_is_one_finding_and_nothing_is_guessed(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $hits = $this->hits();

        $this->assertFalse($hits['live.unreachable']['passed']);
        $this->assertStringContainsString('Connection refused', $hits['live.unreachable']['title']);
        foreach (['live.status', 'live.title', 'tech.viewport', 'tech.html_lang', 'perf.google_fonts', 'seo.missing_product_schema', 'tech.robots_blocks'] as $code) {
            $this->assertArrayNotHasKey($code, $hits, $code.' must not be reported without a real response');
        }
        foreach (['images.lazy_hint', 'perf.requests_hint', 'content.missing_keywords'] as $code) {
            $this->assertArrayNotHasKey($code, $hits, $code.' was removed');
        }
    }

    public function test_title_pattern_canonical_and_cache_are_not_false_alarms(): void
    {
        Http::fake();
        $product = $this->makeProduct('PATTERN-1', 'Patterned mug');

        $hits = $this->hits();
        $this->assertTrue($hits['seo.missing_title']['passed'], 'the default "{name} | {shop}" pattern gives it a title');
        $this->assertStringContainsString('title pattern', $hits['seo.missing_title']['title']);
        $this->assertTrue($hits['seo.missing_canonical']['passed'], 'an empty canonical uses the product address');
        $audit = collect(app(ShopAudit::class)->report()['issues'])->keyBy('id');
        $this->assertSame('ok', $audit['content.product_titles']['severity']);
        $this->assertArrayNotHasKey('content.product_keywords', $audit->all());
        $this->assertArrayNotHasKey('content.canonicals', $audit->all());

        ShopSetting::put('seo.title_pattern', '{shop}');
        ShopAudit::flush();
        $this->assertFalse($this->hits()['seo.missing_title']['passed'], 'a pattern without {name} gives every product the same title');

        $product->translations()->where('language_code', 'en')->update(['canonical_url' => 'https://other.example/mug']);
        $this->assertFalse($this->hits()['seo.missing_canonical']['passed']);

        config(['cache.default' => 'database']);
        $this->assertTrue($this->hits()['perf.file_cache']['passed']);
        config(['cache.default' => 'array']);
        $this->assertFalse($this->hits()['perf.file_cache']['passed']);
    }

    public function test_404s_are_logged_and_can_be_redirected(): void
    {
        Http::fake();
        $product = $this->makeProduct('MOVED-1', 'Blue cotton shirt');
        $target = $this->rewritePath($product);

        $this->get('/blue-cotton-shirt-old')->assertNotFound();
        $this->get('/blue-cotton-shirt-old', ['Referer' => 'https://www.google.com/search?q=shirt'])->assertNotFound();
        $this->get('/missing-photo.png')->assertNotFound();
        $this->get('/blue-cotton-shirt-old', ['User-Agent' => 'WentoCart-StoreHealth/1.1 (+self-check)'])->assertNotFound();

        $row = NotFoundPage::query()->where('path', '/blue-cotton-shirt-old')->first();
        $this->assertNotNull($row);
        $this->assertSame(2, $row->hits, 'Store health\'s own requests are not counted');
        $this->assertSame('www.google.com', $row->referrer_host);
        $this->assertNull(NotFoundPage::query()->where('path', '/missing-photo.png')->first(), 'files are not pages');
        $this->assertFalse($this->hits()['tech.not_found']['passed']);

        $admin = Admin::query()->first();
        $this->actingAs($admin, 'admin')->get('/admin/health/not-found')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Health/NotFound', false)
                ->where('rows.data.0.path', '/blue-cotton-shirt-old')
                ->where('rows.data.0.hits', 2));

        $this->post('/admin/health/not-found/'.$row->id.'/redirect', ['to' => '/does-not-exist'])->assertSessionHasErrors('to');
        $this->post('/admin/health/not-found/'.$row->id.'/redirect', ['to' => 'https://evil.example/x'])->assertSessionHasErrors('to');
        $this->post('/admin/health/not-found/'.$row->id.'/redirect', ['to' => '/'.$target])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('url_redirects', ['from_path' => 'blue-cotton-shirt-old', 'to_path' => $target]);
        $this->assertSame(NotFoundPage::STATUS_REDIRECTED, $row->fresh()->status);
        auth('admin')->logout();
        $this->get('/blue-cotton-shirt-old')->assertRedirect('/'.$target)->assertStatus(301);
        $this->assertTrue($this->hits()['tech.not_found']['passed']);
        $this->assertSame(1, UrlRedirect::query()->count());
    }

    public function test_canonical_keeps_the_folder_a_shop_is_installed_in(): void
    {
        // A shop installed in a folder: its saved address includes /shop.
        ShopUrl::query()->update(['physical_uri' => '/shop/']);
        app()->forgetInstance(StoreContext::class);

        $controller = app(StorefrontController::class);
        $method = new \ReflectionMethod($controller, 'canonicalUrl');
        $request = \Illuminate\Http\Request::create('http://localhost/1-about');

        // Scheme and host alone gave http://localhost/1-about: a page that does not exist.
        $this->assertSame('http://localhost/shop/1-about', $method->invoke($controller, $request, '1-about'));
        $this->assertSame('http://localhost/shop', $method->invoke($controller, $request, ''));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function hits(): array
    {
        return collect(app(HealthAuditor::class)->evaluate())->keyBy('code')->all();
    }

    private function html(string $title, string $description, string $canonical, string $body): string
    {
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1">'
            .'<title>'.$title.'</title><meta name="description" content="'.$description.'">'
            .'<meta name="robots" content="index,follow"><link rel="canonical" href="'.$canonical.'">'
            .'</head><body>'.$body.'</body></html>';
    }

    private function rewritePath(Product $product): string
    {
        $path = UrlRewrite::query()->where('entity_type', 'product')->where('entity_id', $product->id)->value('request_path');
        if ($path === null) {
            $path = strtolower($product->sku);
            UrlRewrite::query()->create(['store_id' => null, 'language_code' => 'en', 'request_path' => $path, 'entity_type' => 'product', 'entity_id' => $product->id]);
        }

        return trim((string) $path, '/');
    }

    private function makeProduct(string $sku, string $name): Product
    {
        $product = Product::query()->create([
            'type' => 'simple',
            'sku' => $sku,
            'price' => 12,
            'stock_qty' => 5,
            'is_enabled' => true,
            'visibility' => 'catalog_search',
            'available_for_order' => true,
            'show_price' => true,
            'manage_stock' => true,
        ]);
        $product->translations()->create([
            'language_code' => 'en',
            'name' => $name,
            'slug' => strtolower($sku),
            'meta_title' => '',
            'meta_description' => '',
        ]);
        $product->unsetRelation('translations');

        return $product;
    }
}
