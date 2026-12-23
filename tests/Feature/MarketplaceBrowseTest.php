<?php

namespace Tests\Feature;

use App\Domain\Auth\Models\Permission;
use App\Domain\Auth\Models\Role;
use App\Domain\Plugin\MarketplaceCatalogClient;
use App\Domain\Plugin\Models\InstalledPlugin;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Admin → Extensions → Browse marketplace.
 */
class MarketplaceBrowseTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://marketplace.test';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'wento.marketplace.url' => self::BASE,
            'wento.marketplace.browse' => true,
            'wento.marketplace.connected' => false,
        ]);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path('extensions/zzfolder'));
        File::deleteDirectory(storage_path('framework/testing/browse-themes'));
        parent::tearDown();
    }

    public function test_listing_is_normalised_with_categories_and_marketplace_links(): void
    {
        $this->fakeMarketplace();
        $this->seed();

        $json = $this->actingAs($this->superAdmin(), 'admin')
            ->getJson('/admin/extensions/marketplace')
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('total', 50)
            ->assertJsonPath('last_page', 3)
            ->assertJsonPath('website', self::BASE)
            ->json();

        $names = array_column($json['categories'], 'name');
        $this->assertSame(['Themes', 'Payments'], $names, 'the parent "Extensions" category only groups the others');

        $stripe = collect($json['items'])->firstWhere('sku', 'wtsstripe');
        $this->assertSame('Stripe All-in-One', $stripe['name']);
        $this->assertSame('Card payments & wallets.', $stripe['short_description']);
        $this->assertTrue($stripe['free']);
        $this->assertSame('Payments', $stripe['category']);
        $this->assertSame('extension', $stripe['kind']);
        $this->assertSame(self::BASE.'/151-stripe-all-in-one', $stripe['url']);
        $this->assertSame('https://cdn.marketplace.test/stripe.webp', $stripe['image']);

        $theme = collect($json['items'])->firstWhere('sku', 'wtmatelier');
        $this->assertSame('Themes', $theme['category']);
        $this->assertSame('theme', $theme['kind']);
        $this->assertNull($theme['image']);
    }

    public function test_results_are_cached_per_query_and_page(): void
    {
        $this->fakeMarketplace();
        $client = app(MarketplaceCatalogClient::class);

        $first = $client->browse('', null, 1);
        $sent = count(Http::recorded());
        $this->assertGreaterThan(0, $sent);

        $again = $client->browse('', null, 1);
        $this->assertSame($first, $again);
        $this->assertCount($sent, Http::recorded(), 'a repeat browse must come from the cache');

        $client->browse('', null, 2);
        $this->assertCount($sent + 1, Http::recorded(), 'another page is its own cache entry');

        $client->browse('stripe', null, 1);
        $this->assertCount($sent + 2, Http::recorded(), 'another search is its own cache entry');
    }

    public function test_search_category_and_page_are_passed_through_and_nothing_else_is_sent(): void
    {
        $this->fakeMarketplace();
        $this->seed();

        $admin = $this->superAdmin();
        $this->actingAs($admin, 'admin')
            ->getJson('/admin/extensions/marketplace?q=stripe&category=67')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('items.0.sku', 'wtsstripe')
            ->assertJsonPath('items.0.category', 'Payments');
        $this->actingAs($admin, 'admin')
            ->getJson('/admin/extensions/marketplace?q=stripe&category=67&page=2')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('page', 2);

        $listing = collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->first(fn (Request $r) => str_contains($r->url(), '/api/v1/store/products') && str_contains($r->url(), 'q=stripe') && preg_match('/[?&]page=2(&|$)/', $r->url()) === 1);
        $this->assertNotNull($listing, 'the search text reaches the marketplace');
        parse_str((string) parse_url($listing->url(), PHP_URL_QUERY), $query);
        $this->assertSame(['per_page' => '24', 'page' => '2', 'q' => 'stripe', 'category_id' => '67'], $query);

        // Privacy: no shop identity, cookies or credentials leave the shop.
        foreach (Http::recorded() as [$request]) {
            $this->assertStringStartsWith(self::BASE.'/api/v1/store/', $request->url());
            $this->assertFalse($request->hasHeader('Cookie'));
            $this->assertFalse($request->hasHeader('Authorization'));
            $this->assertSame('GET', $request->method());
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $params);
            $this->assertSame([], array_diff(array_keys($params), ['per_page', 'page', 'q', 'category_id']));
        }
    }

    public function test_offline_marketplace_gives_a_friendly_empty_state(): void
    {
        Http::fake(fn () => throw new ConnectionException('Could not resolve host'));
        $this->seed();

        $this->actingAs($this->superAdmin(), 'admin')
            ->getJson('/admin/extensions/marketplace')
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('items', [])
            ->assertJsonPath('website', self::BASE);
    }

    public function test_garbage_responses_are_rejected(): void
    {
        $client = app(MarketplaceCatalogClient::class);

        Http::fake(['*' => Http::response('<html><body>Maintenance</body></html>', 200, ['Content-Type' => 'text/html'])]);
        $this->assertFalse($client->browse('a')['ok']);

        Http::fake(['*' => Http::response(['message' => 'not a list'], 200)]);
        $this->assertFalse($client->browse('b')['ok']);

        Http::fake(['*' => Http::response([], 500)]);
        $this->assertFalse($client->browse('c')['ok']);
    }

    public function test_untrusted_item_fields_are_validated_and_reduced_to_plain_text(): void
    {
        Http::fake([
            self::BASE.'/api/v1/store/categories*' => Http::response([], 200),
            self::BASE.'/api/v1/store/products*' => Http::response([
                [
                    'id' => 7,
                    'sku' => 'wtsevil',
                    'name' => '<img src=x onerror=alert(1)>Evil <b>extension</b>',
                    'slug' => 'evil"><script>',
                    'shortDescription' => '<script>alert(1)</script>Hello &amp; welcome',
                    'price' => 0,
                    'baseImageUrl' => 'javascript:alert(1)',
                ],
                ['id' => 8, 'sku' => 'wtsdata', 'name' => 'Data', 'baseImageUrl' => 'data:image/png;base64,AAAA'],
                ['id' => 9, 'sku' => 'wtsuser', 'name' => 'User', 'baseImageUrl' => 'https://user:pw@cdn.test/x.png'],
                ['id' => '10', 'sku' => 'wtsstringid', 'name' => 'String id'],
                ['id' => 11, 'sku' => ['array'], 'name' => 'Bad sku'],
                ['id' => 12, 'sku' => 'wtsnoname', 'name' => ''],
                ['id' => 13, 'sku' => 'wtsoff', 'name' => 'Disabled', 'status' => false],
                'not-an-object',
                ['id' => 14, 'sku' => 'wtspaid', 'name' => 'Paid', 'price' => 19.5, 'formattedPrice' => '<b>$19.50</b>'],
            ], 200, ['X-Total-Count' => '9']),
        ]);

        $result = app(MarketplaceCatalogClient::class)->browse();
        $this->assertTrue($result['ok']);
        $this->assertSame(['wtsevil', 'wtsdata', 'wtsuser', 'wtspaid'], array_column($result['items'], 'sku'));

        $evil = $result['items'][0];
        $this->assertSame('Evil extension', $evil['name']);
        $this->assertSame('alert(1)Hello & welcome', $evil['short_description']);
        $this->assertNull($evil['image']);
        $this->assertSame(self::BASE.'/', $evil['url'], 'a bad slug falls back to the marketplace home page');
        $this->assertNull($result['items'][1]['image']);
        $this->assertNull($result['items'][2]['image']);

        $paid = $result['items'][3];
        $this->assertFalse($paid['free']);
        $this->assertSame('$19.50', $paid['price_label']);

        $encoded = json_encode($result);
        $this->assertStringNotContainsString('<script', $encoded);
        $this->assertStringNotContainsString('javascript:', $encoded);
    }

    public function test_installed_and_on_disk_extensions_are_marked(): void
    {
        $this->seed();
        InstalledPlugin::query()->forceCreate([
            'vendor' => 'acme',
            'name' => 'mkt-widget',
            'display_name' => 'Widget',
            'version' => '1.0.0',
            'type' => 'safe',
            'path' => 'extensions/acme/mkt-widget',
            'is_enabled' => true,
        ]);
        Http::fake([
            self::BASE.'/api/v1/store/categories*' => Http::response([], 200),
            self::BASE.'/api/v1/store/products*' => Http::response([
                ['id' => 1, 'sku' => 'mkt-widget', 'name' => 'Widget'],
                ['id' => 2, 'sku' => 'acme-mkt-widget', 'name' => 'Widget with vendor'],
                ['id' => 3, 'sku' => 'wtsnotinstalled', 'name' => 'Not here'],
            ], 200),
        ]);

        $items = collect($this->actingAs($this->superAdmin(), 'admin')
            ->getJson('/admin/extensions/marketplace')
            ->assertOk()
            ->json('items'))->keyBy('sku');

        $this->assertTrue($items['mkt-widget']['installed']);
        $this->assertSame('acme/mkt-widget', $items['mkt-widget']['installed_id']);
        $this->assertTrue($items['acme-mkt-widget']['installed']);
        $this->assertFalse($items['wtsnotinstalled']['installed']);
        $this->assertNull($items['wtsnotinstalled']['installed_id']);
        $this->assertNull($items['wtsnotinstalled']['remote_id'], 'no one-click install while the download API is not connected');
    }

    public function test_browse_needs_the_same_permission_as_the_extensions_page(): void
    {
        $this->fakeMarketplace();
        $this->seed();

        $this->actingAs($this->staff(['catalog.manage']), 'admin')
            ->getJson('/admin/extensions/marketplace')
            ->assertForbidden();
        $this->actingAs($this->staff(['catalog.manage']), 'admin')
            ->get('/admin/extensions')
            ->assertForbidden();
        Http::assertNothingSent();

        $this->actingAs($this->staff(['apps.manage']), 'admin')
            ->getJson('/admin/extensions/marketplace')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('one_click', false);
    }

    public function test_guests_cannot_browse(): void
    {
        $this->fakeMarketplace();
        $this->getJson('/admin/extensions/marketplace')->assertStatus(401);
        Http::assertNothingSent();
    }

    public function test_no_outbound_request_when_browsing_is_turned_off(): void
    {
        Http::fake();
        config(['wento.marketplace.browse' => false]);
        $this->seed();
        $admin = $this->superAdmin();

        $this->actingAs($admin, 'admin')
            ->getJson('/admin/extensions/marketplace?q=stripe')
            ->assertOk()
            ->assertJsonPath('enabled', false)
            ->assertJsonPath('items', []);

        $this->actingAs($admin, 'admin')
            ->get('/admin/extensions')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('marketplace.browse', false));

        $this->assertSame([], app(MarketplaceCatalogClient::class)->categories());
        Http::assertNothingSent();
    }

    public function test_opening_the_extensions_page_makes_no_outbound_request(): void
    {
        Http::fake();
        $this->seed();

        $this->actingAs($this->superAdmin(), 'admin')
            ->get('/admin/extensions')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('marketplace.browse', true)
                ->where('marketplace.website', self::BASE));
        Http::assertNothingSent();
    }

    public function test_marketplace_url_defaults_to_the_official_site(): void
    {
        $config = require base_path('config/wento.php');
        $this->assertSame('https://marketplace.wentocart.com', $config['marketplace']['url']);
        $this->assertTrue($config['marketplace']['browse']);
        $this->assertStringContainsString('WENTO_MARKETPLACE_BROWSE=', (string) file_get_contents(base_path('.env.example')));

        config(['wento.marketplace.url' => 'javascript:alert(1)']);
        $this->assertFalse(app(MarketplaceCatalogClient::class)->enabled());
    }

    public function test_one_click_install_stays_gated(): void
    {
        Http::fake();
        $this->seed();

        // apps.manage alone may browse but not one-click install.
        $this->actingAs($this->staff(['apps.manage']), 'admin')
            ->post('/admin/extensions/marketplace/install', ['vendor' => 'weblytic', 'name' => 'wtsstripe'])
            ->assertForbidden();

        // Super admin, but the marketplace download API is not connected.
        $this->actingAs($this->superAdmin(), 'admin')
            ->from('/admin/extensions?tab=browse')
            ->post('/admin/extensions/marketplace/install', ['vendor' => 'weblytic', 'name' => 'wtsstripe'])
            ->assertRedirect('/admin/extensions?tab=browse')
            ->assertSessionHas('error', fn ($m) => str_contains((string) $m, 'not available'));

        $this->actingAs($this->superAdmin(), 'admin')
            ->post('/admin/extensions/marketplace/install', ['vendor' => '../etc', 'name' => 'x'])
            ->assertSessionHasErrors('vendor');

        Http::assertNothingSent();
    }

    public function test_one_click_is_offered_to_super_admins_when_the_download_api_lists_the_extension(): void
    {
        config(['wento.marketplace.connected' => true]);
        Http::fake([
            self::BASE.'/api/v1/extensions/catalog*' => Http::response(['items' => [['vendor' => 'acme', 'name' => 'mkt-remote', 'version' => '1.0.0', 'free' => true, 'sha256' => str_repeat('a', 64)]]], 200),
            self::BASE.'/api/v1/store/categories*' => Http::response([], 200),
            self::BASE.'/api/v1/store/products*' => Http::response([['id' => 1, 'sku' => 'mkt-remote', 'name' => 'Remote']], 200),
        ]);
        $this->seed();

        $this->actingAs($this->superAdmin(), 'admin')
            ->getJson('/admin/extensions/marketplace')
            ->assertOk()
            ->assertJsonPath('one_click', true)
            ->assertJsonPath('items.0.remote_id', 'acme/mkt-remote');

        $this->actingAs($this->staff(['apps.manage']), 'admin')
            ->getJson('/admin/extensions/marketplace')
            ->assertOk()
            ->assertJsonPath('one_click', false)
            ->assertJsonPath('items.0.remote_id', null);
    }

    public function test_folder_uploaded_by_hand_shows_install_or_says_why_not(): void
    {
        $this->seed();
        $write = function (string $name, string $json): void {
            File::ensureDirectoryExists(base_path('extensions/zzfolder/'.$name));
            File::put(base_path('extensions/zzfolder/'.$name.'/app.json'), $json);
        };
        $manifest = fn (string $name, array $extra = []) => json_encode([
            'vendor' => 'zzfolder', 'name' => $name, 'display_name' => ucfirst($name), 'version' => '1.0.0',
            'type' => 'safe', 'capabilities' => ['admin.page'],
        ] + $extra);
        $write('ready-kit', $manifest('ready-kit'));
        // Folder name differs from the marketplace SKU; app.json names the product.
        $write('renamed-kit', $manifest('renamed-kit', ['marketplace_id' => 77]));
        $write('broken-kit', '{"vendor": "zzfolder", ');
        $write('moved-kit', $manifest('other-kit'));
        File::ensureDirectoryExists(base_path('extensions/zzfolder/empty-kit'));

        Http::fake([
            self::BASE.'/api/v1/store/categories*' => Http::response([], 200),
            self::BASE.'/api/v1/store/products*' => Http::response([
                ['id' => 1, 'sku' => 'ready-kit', 'name' => 'Ready'],
                ['id' => 77, 'sku' => 'wtsrenamed', 'name' => 'Renamed'],
                ['id' => 3, 'sku' => 'broken-kit', 'name' => 'Broken'],
                ['id' => 4, 'sku' => 'moved-kit', 'name' => 'Moved'],
                ['id' => 5, 'sku' => 'empty-kit', 'name' => 'Empty'],
                ['id' => 6, 'sku' => 'nowhere-kit', 'name' => 'Nowhere'],
            ], 200),
        ]);

        $items = collect($this->actingAs($this->superAdmin(), 'admin')
            ->getJson('/admin/extensions/marketplace')
            ->assertOk()
            ->json('items'))->keyBy('sku');

        $this->assertSame('zzfolder/ready-kit', $items['ready-kit']['local_id']);
        $this->assertNull($items['ready-kit']['local_problem']);
        $this->assertSame('zzfolder/renamed-kit', $items['wtsrenamed']['local_id'], 'matched by marketplace_id in app.json');

        foreach (['broken-kit' => 'not valid JSON', 'moved-kit' => 'extensions/zzfolder/other-kit', 'empty-kit' => 'no app.json'] as $sku => $why) {
            $this->assertNull($items[$sku]['local_id'], $sku);
            $this->assertFalse($items[$sku]['installed'], $sku);
            $this->assertSame('extensions/zzfolder/'.$sku, $items[$sku]['local_path'], $sku);
            $this->assertStringContainsString($why, (string) $items[$sku]['local_problem'], $sku);
        }

        $this->assertNull($items['nowhere-kit']['local_id']);
        $this->assertNull($items['nowhere-kit']['local_problem']);
        $this->assertNull($items['nowhere-kit']['local_path']);
    }

    public function test_theme_folders_count_as_installed_and_broken_ones_say_why(): void
    {
        $this->seed();
        $root = storage_path('framework/testing/browse-themes');
        config(['filesystems.disks.themes_packages.root' => $root]);
        $theme = json_decode((string) file_get_contents(base_path('themes/classic/theme.json')), true);
        File::ensureDirectoryExists($root.'/atelier');
        File::put($root.'/atelier/theme.json', json_encode(['name' => 'atelier', 'display_name' => 'Atelier', 'parent' => 'classic', 'assets' => []] + $theme));
        File::ensureDirectoryExists($root.'/modern');
        File::put($root.'/modern/theme.json', '{ not json');

        $products = [
            ['id' => 550, 'sku' => 'wtmatelier', 'name' => 'Atelier'],
            ['id' => 549, 'sku' => 'wtmmodern', 'name' => 'Modern'],
            ['id' => 548, 'sku' => 'wtmnoir', 'name' => 'Noir'],
        ];
        Http::fake([
            self::BASE.'/api/v1/store/categories*' => Http::response([
                ['id' => 71, 'status' => 1, 'translation' => ['name' => 'Themes', 'slug' => 'themes'], 'children' => []],
            ], 200),
            self::BASE.'/api/v1/store/products*' => Http::response($products, 200),
        ]);

        $items = collect($this->actingAs($this->superAdmin(), 'admin')
            ->getJson('/admin/extensions/marketplace')
            ->assertOk()
            ->json('items'))->keyBy('sku');

        $this->assertTrue($items['wtmatelier']['installed']);
        $this->assertSame('/admin/themes', $items['wtmatelier']['manage_url']);
        $this->assertNull($items['wtmatelier']['local_problem']);

        $this->assertFalse($items['wtmmodern']['installed']);
        $this->assertSame('themes/modern', $items['wtmmodern']['local_path']);
        $this->assertNotEmpty($items['wtmmodern']['local_problem']);

        $this->assertFalse($items['wtmnoir']['installed']);
        $this->assertNull($items['wtmnoir']['local_problem']);
    }

    public function test_admin_ui_has_browse_tab_and_empty_state_points_to_it(): void
    {
        $index = (string) file_get_contents(resource_path('js/admin/Pages/Apps/Index.jsx'));
        $this->assertStringContainsString("switchTab('browse')", $index);
        $this->assertStringContainsString("'admin.apps.tab_browse'", $index);

        $browse = (string) file_get_contents(resource_path('js/admin/Pages/Apps/MarketplaceBrowse.jsx'));
        $this->assertStringNotContainsString('dangerouslySetInnerHTML', $browse);
        $this->assertStringContainsString('rel="noopener noreferrer"', $browse);
        $this->assertStringContainsString('target="_blank"', $browse);
        $this->assertStringContainsString("'admin.apps.mkt_get_it', 'Get it'", $browse);
        $this->assertStringNotContainsString("'admin.apps.mkt_view', 'View'", $browse);
        $this->assertStringContainsString('item.local_problem', $browse);
    }

    /**
     * Fake marketplace: categories Extensions (parent) → Payments, plus Themes; 50 products.
     */
    private function fakeMarketplace(): void
    {
        $products = [];
        $products[] = ['id' => 550, 'sku' => 'wtmatelier', 'type' => 'virtual', 'name' => 'Atelier', 'slug' => 'atelier-theme', 'status' => true, 'shortDescription' => 'Editorial theme.', 'price' => 0, 'baseImageUrl' => null];
        $products[] = ['id' => 151, 'sku' => 'wtsstripe', 'type' => 'virtual', 'name' => 'Stripe All-in-One', 'slug' => 'stripe-all-in-one', 'status' => true, 'shortDescription' => 'Card payments &amp; wallets.', 'price' => 0, 'formattedPrice' => '$0.00', 'baseImageUrl' => 'https://cdn.marketplace.test/stripe.webp'];
        for ($i = 1; $i <= 48; $i++) {
            $products[] = ['id' => 1000 + $i, 'sku' => 'wtsfiller'.$i, 'name' => 'Filler '.$i, 'slug' => 'filler-'.$i, 'price' => 0];
        }

        Http::fake(function (Request $request) use ($products) {
            $url = $request->url();
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            if (str_starts_with($url, self::BASE.'/api/v1/store/categories')) {
                return Http::response([
                    ['id' => 60, 'status' => 1, 'translation' => ['name' => 'Extensions', 'slug' => 'extensions'], 'children' => [['id' => 67]]],
                    ['id' => 71, 'status' => 1, 'translation' => ['name' => 'Themes', 'slug' => 'themes'], 'children' => []],
                    ['id' => 67, 'status' => 1, 'translation' => ['name' => 'Payments', 'slug' => 'payment'], 'children' => []],
                ], 200);
            }
            if (str_starts_with($url, self::BASE.'/api/v1/store/products')) {
                $rows = $products;
                $category = (int) ($q['category_id'] ?? 0);
                if ($category === 71) {
                    $rows = [$products[0]];
                } elseif ($category === 67) {
                    $rows = [$products[1]];
                }
                if (($q['q'] ?? '') !== '') {
                    $rows = array_values(array_filter($rows, fn ($p) => stripos($p['name'], (string) $q['q']) !== false));
                }
                $per = (int) ($q['per_page'] ?? 30);
                $page = (int) ($q['page'] ?? 1);
                $slice = array_slice($rows, ($page - 1) * $per, $per);

                return Http::response($slice, 200, [
                    'X-Total-Count' => (string) count($rows),
                    'X-Total-Pages' => (string) max(1, (int) ceil(count($rows) / $per)),
                ]);
            }

            return Http::response('', 404);
        });
    }

    private function superAdmin(): Admin
    {
        return Admin::query()->orderBy('id')->firstOrFail();
    }

    private function staff(array $slugs): Admin
    {
        $admin = Admin::query()->forceCreate([
            'name' => 'Marketplace staff',
            'email' => 'mkt-staff-'.uniqid().'@example.test',
            'password' => Hash::make('StaffPass1!'),
            'is_enabled' => true,
        ]);
        $role = Role::query()->forceCreate(['slug' => 'role-'.uniqid(), 'name' => 'Staff role']);
        $role->permissions()->sync(collect($slugs)->map(fn (string $slug) => Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'test'],
        )->id)->all());
        $admin->roles()->sync([$role->id]);

        return $admin->fresh();
    }
}
