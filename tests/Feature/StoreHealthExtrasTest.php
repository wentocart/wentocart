<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\UrlRewrite;
use App\Domain\Health\HealthAlerts;
use App\Domain\Health\HealthAuditor;
use App\Domain\Health\Models\HealthFinding;
use App\Domain\Health\Models\HealthScan;
use App\Domain\Health\NotFoundRecorder;
use App\Domain\Health\PageSpeedCheck;
use App\Domain\Settings\Models\Setting;
use App\Domain\Settings\ShopSetting;
use App\Domain\Store\Models\Store;
use App\Mail\ShopHtmlMail;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Store Health 1.1.0, part two: category and brand SEO, Google PageSpeed Insights,
 * the search and social preview, and the alert email.
 */
class StoreHealthExtrasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        NotFoundRecorder::reset();
        Cache::forget(PageSpeedCheck::CACHE_KEY);
    }

    public function test_category_titles_descriptions_and_default_robots_are_checked(): void
    {
        config(['app.url' => 'http://localhost']);
        Http::fake(fn () => Http::response($this->html('Home', 'Home page of the shop.', ''), 200, ['Content-Type' => 'text/html']));
        $root = Category::query()->whereNull('parent_id')->orderBy('id')->first()
            ?? Category::query()->create(['is_enabled' => true, 'position' => 0]);
        foreach (['dup-a', 'dup-b'] as $slug) {
            Category::query()->create(['parent_id' => $root->id, 'is_enabled' => true, 'position' => 0])
                ->translations()->create(['language_code' => 'en', 'name' => 'Summer sale', 'slug' => $slug]);
        }
        Category::query()->create(['parent_id' => $root->id, 'is_enabled' => true, 'position' => 0])
            ->translations()->create(['language_code' => 'en', 'name' => 'Described', 'slug' => 'described', 'meta_title' => 'Described things', 'meta_description' => 'All described things.']);
        ShopSetting::put('seo.default_robots', 'noindex,follow');

        $hits = $this->hits();

        $this->assertFalse($hits['seo.category_titles']['passed']);
        $this->assertStringContainsString('Summer sale', implode(' ', $hits['seo.category_titles']['samples']));
        $this->assertFalse($hits['seo.category_descriptions']['passed']);
        $this->assertContains('Summer sale', $hits['seo.category_descriptions']['samples']);
        $this->assertNotContains('Described', $hits['seo.category_descriptions']['samples']);
        $this->assertFalse($hits['seo.default_noindex']['passed']);

        ShopSetting::put('seo.default_robots', 'index,follow');
        $this->assertTrue($this->hits()['seo.default_noindex']['passed']);
    }

    public function test_pagespeed_is_off_by_default_and_skips_a_local_shop(): void
    {
        config(['app.url' => 'http://localhost']);
        Http::fake(fn () => Http::response($this->html('Home page title', 'Home page of the shop.', ''), 200, ['Content-Type' => 'text/html']));

        $hits = $this->hits();
        $this->assertArrayNotHasKey('perf.pagespeed_score', $hits);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'googleapis.com'));

        ShopSetting::put(PageSpeedCheck::ENABLED_KEY, '1');
        $hits = $this->hits();
        $this->assertArrayNotHasKey('perf.pagespeed_score', $hits, 'Google cannot reach localhost: nothing is invented');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'googleapis.com'));
        $this->assertStringContainsString('local', (string) PageSpeedCheck::last()['reason']);
    }

    public function test_pagespeed_scores_and_real_visitor_vitals_become_findings(): void
    {
        config(['app.url' => 'https://shop.wentocart-demo.com']);
        ShopSetting::put(PageSpeedCheck::ENABLED_KEY, '1');
        ShopSetting::put(PageSpeedCheck::API_KEY, 'AIzaTestKey123');
        $this->assertNotSame('AIzaTestKey123', Setting::query()->where('key', 'like', '%pagespeed.api_key')->value('value'), 'the key is stored encrypted');

        Http::fake(function (Request $request) {
            if (str_starts_with($request->url(), PageSpeedCheck::ENDPOINT)) {
                return Http::response([
                    'lighthouseResult' => [
                        'categories' => ['performance' => ['score' => 0.41]],
                        'audits' => ['largest-contentful-paint' => ['numericValue' => 5200], 'cumulative-layout-shift' => ['numericValue' => 0.02], 'total-blocking-time' => ['numericValue' => 640]],
                    ],
                    'loadingExperience' => [
                        'id' => $request['url'],
                        'overall_category' => 'SLOW',
                        'metrics' => [
                            'LARGEST_CONTENTFUL_PAINT_MS' => ['percentile' => 4100, 'category' => 'SLOW'],
                            'INTERACTION_TO_NEXT_PAINT' => ['percentile' => 150, 'category' => 'FAST'],
                            'CUMULATIVE_LAYOUT_SHIFT_SCORE' => ['percentile' => 5, 'category' => 'FAST'],
                        ],
                    ],
                ]);
            }
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return Http::response($this->html('A good title for page', 'A description of this page.', ''), 200, ['Content-Type' => 'text/html']);
        });

        $hits = $this->hits();

        $this->assertFalse($hits['perf.pagespeed_score']['passed']);
        $this->assertStringContainsString('41/100', $hits['perf.pagespeed_score']['title']);
        $this->assertFalse($hits['perf.core_web_vitals']['passed']);
        $this->assertStringContainsString('LCP 4.1 s (poor)', implode(' ', $hits['perf.core_web_vitals']['samples']));
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), PageSpeedCheck::ENDPOINT) && $r['key'] === 'AIzaTestKey123' && $r['strategy'] === 'mobile');

        $this->actingAs(Admin::query()->firstOrFail(), 'admin')
            ->get('/admin/health/performance')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('pagespeed.enabled', true)->where('pagespeed.report.measured', true));
        $this->actingAs(Admin::query()->firstOrFail(), 'admin')
            ->get('/admin/health/settings')
            ->assertInertia(fn ($page) => $page->where('pagespeedKeySet', true)->missing('settings.pagespeed_api_key'));
    }

    public function test_preview_shows_the_live_google_and_social_card_with_checks(): void
    {
        config(['app.url' => 'http://localhost']);
        $product = $this->makeProduct();
        $path = trim((string) UrlRewrite::query()->where('entity_type', 'product')->where('entity_id', $product->id)->value('request_path'), '/');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

        Http::fake(function (Request $request) use ($png) {
            if (str_ends_with($request->url(), '/share.png')) {
                return Http::response($png, 200, ['Content-Type' => 'image/png']);
            }

            return Http::response($this->html(str_repeat('Very long product title ', 4), 'Short.', '<meta property="og:image" content="/share.png"><meta property="og:title" content="Social title">'), 200, ['Content-Type' => 'text/html']);
        });
        $admin = Admin::query()->firstOrFail();

        $response = $this->actingAs($admin, 'admin')->get('/admin/health/inspector?q='.$product->sku)->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('page.url', 'http://localhost/'.$path)
            ->where('page.social.title', 'Social title')
            ->where('page.social.image', 'http://localhost/share.png')
            ->where('error', null));
        $checks = collect($response->viewData('page')['props']['page']['checks'])->pluck('text')->implode(' | ');
        $this->assertStringContainsString('Google usually shows about 60', $checks);
        $this->assertStringContainsString('The description is short', $checks);
        $this->assertStringContainsString('1×1 px', $checks);

        $this->actingAs($admin, 'admin')->get('/admin/health/inspector?q='.urlencode('https://evil.example/x'))
            ->assertInertia(fn ($page) => $page->where('page', null)->where('error', 'Only pages of this shop can be previewed.'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'evil.example'));
        $this->actingAs($admin, 'admin')->get('/admin/health/inspector?q=NO-SUCH-SKU')
            ->assertInertia(fn ($page) => $page->where('page', null)->where('error', fn ($e) => str_contains((string) $e, 'No product')));
    }

    public function test_alert_email_on_score_drop_or_new_critical_issue_only(): void
    {
        Mail::fake();
        Store::query()->update(['email' => 'owner@shop.test']);
        Setting::setValue('shop_email', 'owner@shop.test');
        $previous = $this->scan(92);

        // Small change, nothing critical: no email.
        $quiet = $this->scan(90);
        $this->assertFalse(app(HealthAlerts::class)->afterScan($quiet, $previous)['sent']);
        Mail::assertNothingSent();

        // A 7-point drop.
        $dropped = $this->scan(85);
        $result = app(HealthAlerts::class)->afterScan($dropped, $previous);
        $this->assertTrue($result['sent']);
        $this->assertSame('Score dropped 7 points to 85', $result['headline']);
        Mail::assertSent(ShopHtmlMail::class, fn (ShopHtmlMail $m) => $m->hasTo('owner@shop.test') && str_contains($m->emailSubject, 'Score dropped 7 points'));

        // A new critical finding, score steady.
        $critical = $this->scan(91);
        HealthFinding::query()->create([
            'scan_id' => $critical->id, 'rule_code' => 'tech.robots_blocks', 'category' => 'technical', 'severity' => 'critical',
            'status' => 'open', 'title' => 'robots.txt blocks every page (Disallow: /)', 'first_detected_at' => now(),
        ]);
        $result = app(HealthAlerts::class)->afterScan($critical, $previous);
        $this->assertSame('1 new critical issue', $result['headline']);

        // Settings off: nothing.
        ShopSetting::put('health.notify_critical', '0');
        ShopSetting::put('health.notify_score_drop', '0');
        $this->assertFalse(app(HealthAlerts::class)->afterScan($critical, $previous)['sent']);
        $this->assertFalse(app(HealthAlerts::class)->afterScan($dropped, $previous)['sent']);
    }

    private function scan(int $score): HealthScan
    {
        return HealthScan::query()->create([
            'uuid' => (string) Str::uuid(), 'type' => 'full', 'status' => 'completed', 'overall_score' => $score,
            'started_at' => now()->subMinute(), 'completed_at' => now(),
        ]);
    }

    /** @return array<string, array<string, mixed>> */
    private function hits(): array
    {
        return collect(app(HealthAuditor::class)->evaluate())->keyBy('code')->all();
    }

    private function html(string $title, string $description, string $head): string
    {
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
            .'<title>'.$title.'</title><meta name="description" content="'.$description.'">'.$head
            .'</head><body><h1>Page</h1></body></html>';
    }

    private function makeProduct(): Product
    {
        $product = Product::query()->create([
            'type' => 'simple', 'sku' => 'PREV-1', 'price' => 10, 'stock_qty' => 3, 'is_enabled' => true,
            'visibility' => 'catalog_search', 'available_for_order' => true, 'show_price' => true, 'manage_stock' => true,
        ]);
        $product->translations()->create(['language_code' => 'en', 'name' => 'Preview mug', 'slug' => 'preview-mug']);
        if (! UrlRewrite::query()->where('entity_type', 'product')->where('entity_id', $product->id)->exists()) {
            UrlRewrite::query()->create(['store_id' => null, 'language_code' => 'en', 'request_path' => 'preview-mug', 'entity_type' => 'product', 'entity_id' => $product->id]);
        }

        return $product;
    }
}
