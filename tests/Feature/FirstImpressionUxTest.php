<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\Product;
use App\Domain\Marketing\Support\StorefrontQuietPages;
use App\Domain\Ops\ShopStats;
use App\Domain\Plugin\PageDocument;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\Support\ModuleBuses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * 1.1.0 "first impressions": no marketing popups on cart / checkout / account pages, a clean mobile and
 * laptop storefront header, a one-line admin search and no fake KPI trends on a new shop.
 */
class FirstImpressionUxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        ModuleBuses::flush();
    }

    protected function tearDown(): void
    {
        ModuleBuses::flush();
        parent::tearDown();
    }

    public function test_checkout_cart_order_and_account_pages_are_marketing_quiet(): void
    {
        foreach (['/cart', '/checkout', '/checkout/', '/order/100045', '/order-status', '/login', '/register',
            '/forgot-password', '/reset-password', '/account', '/account/orders/100045', '/CHECKOUT?step=2'] as $path) {
            $this->assertTrue(StorefrontQuietPages::isQuiet($path), $path.' should hide marketing popups');
        }
        foreach (['/', '/catalog', '/deal', '/product-slug', '/orders-and-returns', '/carton', '/accounting'] as $path) {
            $this->assertFalse(StorefrontQuietPages::isQuiet($path), $path.' may show marketing popups');
        }
    }

    public function test_merchants_can_add_quiet_pages_in_config(): void
    {
        config(['wento.storefront.marketing_quiet_paths' => ['/quote/', 'not a path!', '/']]);

        $this->assertContains('/quote', StorefrontQuietPages::prefixes());
        $this->assertNotContains('/', StorefrontQuietPages::prefixes());
        $this->assertTrue(StorefrontQuietPages::isQuiet('/quote/abc'));
        $this->assertFalse(StorefrontQuietPages::isQuiet('/'));
    }

    public function test_quiet_list_reaches_the_storefront_boot_and_shop_api(): void
    {
        $this->seed();

        $html = (string) $this->get('/cart')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#window\.__WENTO__ = (\{.*?\});</script>#s', $html);
        preg_match('#window\.__WENTO__ = (\{.*?\});</script>#s', $html, $m);
        $boot = json_decode($m[1], true);
        $this->assertIsArray($boot);
        $this->assertSame(StorefrontQuietPages::prefixes(), $boot['marketing_quiet'] ?? null);
        $this->assertContains('/checkout', $boot['marketing_quiet']);

        $this->getJson('/api/v1/shop')
            ->assertOk()
            ->assertJsonPath('marketing.quiet_paths', StorefrontQuietPages::prefixes());
    }

    public function test_extension_widgets_can_be_flagged_as_marketing(): void
    {
        $dir = storage_path('framework/testing/'.uniqid('popup_', true));
        File::ensureDirectoryExists($dir.'/assets');
        $manifest = PluginManifest::fromArray([
            'vendor' => 'acme',
            'name' => 'promo',
            'display_name' => 'Promo',
            'version' => '1.0.0',
            'author' => 'test',
            'type' => 'safe',
            'description' => 'test',
            'capabilities' => ['storefront.slot'],
        ], $dir, false);

        ModuleBuses::slot($manifest, 'storefront.layout.body_end', fn () => [
            ['type' => 'widget', 'id' => 'promo-popup', 'marketing' => true],
            ['type' => 'widget', 'id' => 'promo-badge'],
        ]);
        $blocks = ModuleBuses::collectSlots('storefront.layout.body_end');

        $this->assertTrue($blocks[0]['marketing'] ?? false);
        $this->assertArrayNotHasKey('marketing', $blocks[1]);
        File::deleteDirectory($dir);
    }

    public function test_storefront_popup_host_follows_the_quiet_list(): void
    {
        $lib = (string) file_get_contents(base_path('storefront/src/lib/marketingQuiet.js'));
        foreach (StorefrontQuietPages::DEFAULT_PREFIXES as $prefix) {
            $this->assertStringContainsString("'".$prefix."'", $lib, 'JS fallback list must match the PHP list');
        }

        $deal = (string) file_get_contents(base_path('storefront/src/components/DealBellBanner.jsx'));
        $this->assertStringContainsString('isMarketingQuietPath(location.pathname)', $deal);
        $this->assertStringContainsString('MOBILE_SEEN_KEY', $deal);

        $blocks = (string) file_get_contents(base_path('storefront/src/components/ModuleBlocks.jsx'));
        $this->assertStringContainsString('!(quiet && slot?.marketing)', $blocks);

        $shell = (string) file_get_contents(base_path('storefront/src/Shell.jsx'));
        $this->assertStringContainsString('publishMarketingRoute(location.pathname)', $shell);

        $css = (string) file_get_contents(base_path('storefront/src/styles.css'));
        $this->assertStringContainsString("html[data-marketing-quiet='1'] [data-wento-marketing]", $css);
    }

    public function test_classic_header_css_stacks_search_under_icons_on_phones_and_keeps_desktop_nav_on_one_line(): void
    {
        foreach (['themes/classic/assets/header.css', 'public/themes/classic/assets/header.css'] as $file) {
            $css = (string) file_get_contents(base_path($file));
            $tail = substr($css, (int) strrpos($css, 'Phones: row 1 = menu, logo, icons'));
            $this->assertStringContainsString('#header .cx-wood-col-center.header-center {', $tail, $file);
            $this->assertMatchesRegularExpression('/cx-wood-col-center\.header-center \{[^}]*position: relative;[^}]*top: auto;/s', $tail, $file);
            $this->assertMatchesRegularExpression('/#search_block_top #searchbox \{[^}]*display: flex !important;/s', $tail, $file);
            $this->assertMatchesRegularExpression('/@media \(min-width: 1025px\) \{\s*#header \.cx-cat-nav \{ flex-wrap: nowrap; \}/', $css, $file);
        }

        $header = (string) file_get_contents(base_path('storefront/src/components/ClassicHeader.jsx'));
        $this->assertStringContainsString('useNavOverflow(navRef, moreRef, navItems)', $header);
        $this->assertStringContainsString('<CategoryNavMore items={overflowCats}', $header);
    }

    public function test_admin_search_stays_on_one_line(): void
    {
        $classes = (string) file_get_contents(base_path('resources/js/admin/ui/classes.js'));
        $this->assertMatchesRegularExpression("/topSearch: '[^']*whitespace-nowrap[^']*'/", $classes);
        $this->assertMatchesRegularExpression("/topSearchLabel: '[^']*truncate[^']*'/", $classes);

        $layout = (string) file_get_contents(base_path('resources/js/admin/Pages/Layout.jsx'));
        $this->assertStringContainsString("t('admin.shell.search_short', 'Search…')", $layout);

        $en = json_decode((string) file_get_contents(database_path('i18n/ui/en-source.json')), true);
        $this->assertSame('Search…', $en['admin.shell.search_short']['source'] ?? null);
    }

    public function test_new_shop_kpis_have_no_trend_instead_of_100_percent(): void
    {
        $this->seed();
        Product::query()->update(['created_at' => now()->subDays(2)]);
        ShopStats::flushProducts();

        $stats = ShopStats::productStats();
        $this->assertGreaterThan(0, $stats['total']);
        $this->assertNull($stats['total_trend'], 'No products before the last 30 days: no trend to show');
        $this->assertNull($stats['new_trend']);

        // With a real previous period the percentage comes back.
        Product::query()->update(['created_at' => now()->subDays(45)]);
        ShopStats::flushProducts();
        $this->assertSame(0.0, ShopStats::productStats()['total_trend']);

        $kpis = PageDocument::sanitize(['title' => 'X', 'kpis' => [
            ['label' => 'Total', 'value' => '3', 'trend' => 4.2],
            ['label' => 'Open', 'value' => '1'],
        ]])['kpis'];
        $this->assertArrayNotHasKey('hide_trend', $kpis[0]);
        $this->assertTrue($kpis[1]['hide_trend'] ?? false);

        $cards = (string) file_get_contents(base_path('resources/js/admin/ui/KpiCards.jsx'));
        $this->assertStringContainsString('!hasTrend(item.trend)', $cards);
        $this->assertStringNotContainsString('?? 0),', $cards);
    }
}
