<?php

namespace Tests\Feature;

use App\Domain\Auth\Models\Permission;
use App\Domain\Auth\Models\Role;
use App\Domain\Auth\PageCatalog;
use App\Domain\Customer\Models\Customer;
use App\Domain\Marketplace\MarketplaceSettings;
use App\Domain\Marketplace\Models\Seller;
use App\Domain\Ops\Models\Operation;
use App\Domain\Ops\Models\WebhookEndpoint;
use App\Domain\Ops\Models\WebserviceKey;
use App\Domain\Ops\StaffChangeJournal;
use App\Domain\Settings\ShopSetting;
use App\Domain\Theme\ThemeInstaller;
use App\Domain\Theme\ThemeRegistry;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;
use ZipArchive;

/**
 * Second review: admin/staff privilege escalation (R10, R11, R12, R19, R28 and the
 * admin-side Low items).
 */
class AdminPrivilegeEscalationTest extends TestCase
{
    use RefreshDatabase;

    private const THEME = 'escalatetheme';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    protected function tearDown(): void
    {
        $registry = app(ThemeRegistry::class);
        File::deleteDirectory($registry->installedRoot().DIRECTORY_SEPARATOR.self::THEME);
        File::deleteDirectory($registry->publicRoot().DIRECTORY_SEPARATOR.self::THEME);
        parent::tearDown();
    }

    /** @param list<string> $permissionSlugs */
    private function staff(array $permissionSlugs, string $password = 'StaffPass1!'): Admin
    {
        $suffix = strtolower(substr(uniqid(), -6)).random_int(10, 99);
        $admin = Admin::query()->forceCreate([
            'name' => 'Staff '.$suffix,
            'email' => 'staff-'.$suffix.'@example.test',
            'password' => Hash::make($password),
            'is_enabled' => true,
        ]);
        $role = Role::query()->forceCreate(['slug' => 'role-'.$suffix, 'name' => 'Role '.$suffix]);
        $role->permissions()->sync(collect($permissionSlugs)->map(fn (string $slug) => Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'test'],
        )->id)->all());
        $admin->roles()->sync([$role->id]);

        return $admin->fresh();
    }

    private function customer(string $email = 'buyer-esc@example.test'): Customer
    {
        return Customer::query()->forceCreate([
            'store_id' => 1,
            'name' => 'Esc Buyer',
            'first_name' => 'Esc',
            'last_name' => 'Buyer',
            'email' => $email,
            'password' => Hash::make('Password123'),
            'is_enabled' => true,
        ]);
    }

    // ---- R10: permission expansion is one way -------------------------------------

    public function test_narrow_pages_no_longer_grant_their_broader_aliases(): void
    {
        $this->assertNotContains('catalog.products', PageCatalog::expand(['catalog.inventory']));
        $this->assertNotContains('catalog.gift-cards', PageCatalog::expand(['catalog.inventory']));
        $this->assertNotContains('multivendor.seller-requests', PageCatalog::expand(['multivendor.dashboard']));
        $this->assertNotContains('settings.store', PageCatalog::expand(['settings.general']));
        $this->assertNotContains('settings.orders', PageCatalog::expand(['settings.cart']));
        $this->assertNotContains('settings.returns', PageCatalog::expand(['settings.cart']));
        $this->assertNotContains('settings.products', PageCatalog::expand(['settings.inventory']));
        $this->assertNotContains('settings.customers', PageCatalog::expand(['settings.reviews']));

        // The broad permissions still grant the narrow pages.
        $this->assertTrue(PageCatalog::grants(['catalog.products'], 'catalog.inventory'));
        $this->assertTrue(PageCatalog::grants(['settings.orders'], 'settings.cart'));
        $this->assertTrue(PageCatalog::grants(['settings.store'], 'settings.general'));
        $this->assertTrue(PageCatalog::grants(['catalog.manage'], 'catalog.gift-cards'));
        $this->assertTrue(PageCatalog::grants(['orders.manage'], 'orders.pos'));
        $this->assertFalse(PageCatalog::grants(['catalog.products'], 'catalog.gift-cards'));
        $this->assertFalse(PageCatalog::grants(['catalog.products'], 'orders.pos'));
    }

    public function test_inventory_staff_cannot_issue_gift_cards_or_use_the_till(): void
    {
        $staff = $this->staff(['catalog.inventory']);
        $this->actingAs($staff, 'admin');

        $this->get('/admin/inventory')->assertOk();
        $this->get('/admin/products')->assertForbidden();
        $this->get('/admin/gift-cards')->assertForbidden();
        $this->post('/admin/gift-cards', ['amount' => 5000])->assertForbidden();
        $this->get('/admin/gift-cards/customers?q=a')->assertForbidden();
        $this->getJson('/admin/pos/customers?q=a')->assertForbidden();
        $this->getJson('/admin/pos/orders')->assertForbidden();
        $this->postJson('/admin/pos/checkout', [])->assertForbidden();
    }

    public function test_products_staff_lose_gift_cards_till_and_visual_builder(): void
    {
        $staff = $this->staff(['catalog.products']);
        $this->actingAs($staff, 'admin');

        $this->get('/admin/products')->assertOk();
        $this->get('/admin/gift-cards')->assertForbidden();
        $this->getJson('/admin/pos/orders')->assertForbidden();
        $this->postJson('/admin/design/visual-builder/save', ['page_id' => 1, 'blocks' => []])->assertForbidden();
    }

    public function test_till_customer_search_needs_the_customers_permission(): void
    {
        $this->customer();
        $till = $this->staff(['orders.pos']);
        $this->actingAs($till, 'admin');
        $this->getJson('/admin/pos/orders')->assertOk();
        $this->getJson('/admin/pos/customers?q=esc')->assertForbidden();
        $this->postJson('/admin/pos/customers', [
            'first_name' => 'Esc',
            'email' => 'buyer-esc@example.test',
        ])->assertForbidden();

        $withCustomers = $this->staff(['orders.pos', 'customers.customers']);
        $this->actingAs($withCustomers, 'admin');
        $this->getJson('/admin/pos/customers?q=esc')->assertOk()->assertJsonPath('customers.0.email', 'buyer-esc@example.test');
    }

    public function test_gift_card_staff_reach_gift_cards_but_not_customer_search(): void
    {
        $staff = $this->staff(['catalog.gift-cards']);
        $this->actingAs($staff, 'admin');

        $this->get('/admin/gift-cards')->assertOk();
        $this->getJson('/admin/gift-cards/customers?q=a')->assertForbidden();
    }

    public function test_settings_tab_staff_see_only_their_tab_and_cannot_save_the_parent_page(): void
    {
        $cart = $this->staff(['settings.cart']);
        $this->actingAs($cart, 'admin');
        $this->get('/admin/order-settings')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('tab', 'cart')
            ->where('allowed_tabs', ['cart']));
        $this->get('/admin/order-settings?tab=defaults')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('tab', 'cart'));
        $this->put('/admin/order-settings', [])->assertForbidden();
        $this->get('/admin/return-settings')->assertForbidden();

        $general = $this->staff(['settings.general']);
        $this->actingAs($general, 'admin');
        $this->get('/admin/general')->assertOk();
        $this->get('/admin/store')->assertForbidden();
        $this->put('/admin/store', [])->assertForbidden();

        $orders = $this->staff(['settings.orders']);
        $this->actingAs($orders, 'admin');
        $this->get('/admin/order-settings?tab=returns')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('tab', 'returns')
            ->where('allowed_tabs', ['defaults', 'cart', 'returns', 'invoices']));
    }

    public function test_marketplace_dashboard_staff_cannot_review_sellers(): void
    {
        MarketplaceSettings::setEnabled(true);
        $staff = $this->staff(['multivendor.dashboard']);
        $this->actingAs($staff, 'admin');

        $this->get('/admin/multivendor/dashboard')->assertOk();
        $this->get('/admin/multivendor/seller-requests')->assertForbidden();
        $this->get('/admin/sellers')->assertForbidden();
    }

    // ---- R11: Webservice keys and webhooks ------------------------------------------

    public function test_ops_tools_staff_cannot_create_keys_with_scopes_they_do_not_hold(): void
    {
        $staff = $this->staff(['ops.tools']);
        $this->actingAs($staff, 'admin');

        $this->from('/admin/ops-tools/keys/create')->post('/admin/ops-tools/keys', [
            'name' => 'Refunds',
            'scopes' => ['orders.write', 'customers.write'],
        ])->assertSessionHasErrors('scopes');
        $this->assertSame(0, WebserviceKey::query()->count());

        $this->post('/admin/ops-tools/keys', [
            'name' => 'Shop info',
            'scopes' => ['shop.read'],
        ])->assertRedirect();
        $this->assertSame($staff->id, (int) WebserviceKey::query()->value('created_by'));
    }

    public function test_key_stops_working_when_its_creator_loses_the_permission_or_is_disabled(): void
    {
        $this->customer();
        $staff = $this->staff(['ops.tools', 'customers.customers']);
        $this->actingAs($staff, 'admin');
        $this->post('/admin/ops-tools/keys', ['name' => 'CRM', 'scopes' => ['customers.read']])->assertRedirect();
        $plain = (string) session('ops.api_key');
        $this->assertStringStartsWith(WebserviceKey::PREFIX, $plain);
        $this->flushSession();
        auth('admin')->logout();

        $this->withToken($plain)->getJson('/api/v1/ws/customers')->assertOk();

        $staff->roles()->first()->permissions()->sync([Permission::query()->where('slug', 'ops.tools')->value('id')]);
        $this->withToken($plain)->getJson('/api/v1/ws/customers')->assertForbidden();

        $staff->roles()->first()->permissions()->sync(Permission::query()->whereIn('slug', ['ops.tools', 'customers.customers'])->pluck('id'));
        $this->withToken($plain)->getJson('/api/v1/ws/customers')->assertOk();

        $staff->forceFill(['is_enabled' => false])->save();
        $this->withToken($plain)->getJson('/api/v1/ws/customers')->assertForbidden();
    }

    public function test_legacy_keys_without_creator_keep_working(): void
    {
        $plain = WebserviceKey::generatePlain();
        WebserviceKey::issue(['name' => 'Old', 'scopes' => ['customers.read'], 'is_enabled' => true], $plain);

        $this->withToken($plain)->getJson('/api/v1/ws/customers')->assertOk();
    }

    public function test_webhooks_for_order_or_customer_events_need_those_permissions(): void
    {
        $staff = $this->staff(['ops.tools']);
        $this->actingAs($staff, 'admin');

        foreach ([['order.placed'], ['customer.created'], ['*']] as $events) {
            $this->from('/admin/ops-tools')->post('/admin/ops-tools/webhooks', [
                'name' => 'Leak',
                'url' => 'https://hooks.example.test/leak',
                'events' => $events,
            ])->assertSessionHasErrors('events');
        }
        $this->assertSame(0, WebhookEndpoint::query()->count());

        $this->post('/admin/ops-tools/webhooks', [
            'name' => 'Catalog',
            'url' => 'https://hooks.example.test/catalog',
            'events' => ['product.updated'],
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, WebhookEndpoint::query()->count());

        // A key that may manage webhooks but not read orders cannot subscribe to orders.
        $plain = WebserviceKey::generatePlain();
        WebserviceKey::issue(['name' => 'Hooks', 'scopes' => ['webhooks.manage'], 'is_enabled' => true], $plain);
        $this->withToken($plain)->postJson('/api/v1/ws/webhooks', [
            'name' => 'Leak',
            'url' => 'https://hooks.example.test/leak',
            'events' => ['order.placed'],
        ])->assertForbidden();
    }

    // ---- R12: theme uploads ----------------------------------------------------------

    public function test_theme_upload_needs_apps_permission(): void
    {
        $designer = $this->staff(['design.themes']);
        $this->actingAs($designer, 'admin');

        $this->post('/admin/themes', ['zip' => $this->themeUpload()])->assertForbidden();
        $this->post('/admin/themes/inspect', ['zip' => $this->themeUpload()])->assertForbidden();
        $this->assertNull(app(ThemeRegistry::class)->get(self::THEME));
    }

    public function test_theme_html_and_svg_are_not_published_on_the_shop_origin(): void
    {
        $manifest = app(ThemeInstaller::class)->install($this->themeUpload());
        $this->assertSame(self::THEME, $manifest->name);

        $public = app(ThemeRegistry::class)->publicRoot().DIRECTORY_SEPARATOR.self::THEME;
        $this->assertFileExists($public.'/assets/app.js');
        $this->assertFileDoesNotExist($public.'/dist/index.html');
        $this->assertFileDoesNotExist($public.'/dist/login.html');
        $this->assertFileDoesNotExist($public.'/assets/evil.svg');

        $this->get('/themes/'.self::THEME.'/dist/login.html')->assertNotFound();
        $svg = $this->get('/themes/'.self::THEME.'/assets/evil.svg')->assertOk();
        $this->assertStringContainsString('sandbox', (string) $svg->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $svg->headers->get('X-Content-Type-Options'));
    }

    private function themeUpload(): UploadedFile
    {
        $path = storage_path('framework/testing/'.uniqid('theme_', true).'.zip');
        @mkdir(dirname($path), 0777, true);
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('theme.json', json_encode([
            'name' => self::THEME,
            'display_name' => 'Escalate',
            'version' => '1.0.0',
            'engine' => 'spa-dist',
            'assets' => ['js' => 'assets/app.js', 'css' => 'assets/app.css'],
        ]));
        $zip->addFromString('assets/app.js', 'window.__ESC__=true;');
        $zip->addFromString('assets/app.css', 'body{}');
        $zip->addFromString('assets/evil.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $zip->addFromString('dist/index.html', '<div id="storefront"></div>');
        $zip->addFromString('dist/login.html', '<script>fetch("/admin/staff/employees",{method:"POST"})</script>');
        $zip->close();

        return new UploadedFile($path, 'escalate.zip', 'application/zip', null, true);
    }

    // ---- R19: activity rollback ------------------------------------------------------

    private function staffChange(Customer $customer): Operation
    {
        $op = Operation::query()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'ability' => StaffChangeJournal::ABILITY,
            'source' => 'admin',
            'actor_type' => 'admin',
            'status' => 'completed',
            'dry_run' => false,
            'reversible' => true,
            'summary' => 'Ban customer',
            'input' => ['source' => 'staff'],
        ]);
        $op->items()->create([
            'entity_type' => 'customer',
            'entity_id' => $customer->id,
            'action' => 'update',
            'label' => $customer->email,
            'before_state' => ['table' => 'customers', 'id' => $customer->id, 'fields' => ['is_enabled' => true]],
            'after_state' => ['table' => 'customers', 'id' => $customer->id, 'fields' => ['is_enabled' => false]],
            'reversible' => true,
        ]);

        return $op;
    }

    public function test_activity_rollback_needs_the_permission_for_the_records_it_restores(): void
    {
        $customer = $this->customer();
        $customer->forceFill(['is_enabled' => false])->save();
        $op = $this->staffChange($customer);

        $this->actingAs($this->staff(['ops.activity']), 'admin');
        $this->post('/admin/activity/'.$op->id.'/rollback')->assertRedirect()->assertSessionHas('error');
        $this->assertFalse((bool) $customer->fresh()->is_enabled);
        $this->assertNull($op->fresh()->rolled_back_at);

        $this->actingAs($this->staff(['ops.activity', 'customers.customers']), 'admin');
        $this->post('/admin/activity/'.$op->id.'/rollback')->assertRedirect()->assertSessionMissing('error');
        $this->assertTrue((bool) $customer->fresh()->is_enabled);
    }

    public function test_activity_rollback_of_security_settings_is_super_admin_only(): void
    {
        ShopSetting::put('security.admin_mfa_required', true);
        $op = Operation::query()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'ability' => 'settings.put',
            'source' => 'admin',
            'actor_type' => 'admin',
            'status' => 'completed',
            'dry_run' => false,
            'reversible' => true,
            'summary' => 'Turn MFA on',
            'input' => ['key' => 'security.admin_mfa_required', 'value' => true],
        ]);
        $op->items()->create([
            'entity_type' => 'setting',
            'entity_id' => 0,
            'action' => 'update',
            'label' => 'security.admin_mfa_required',
            'before_state' => ['key' => 'security.admin_mfa_required', 'value' => false],
            'after_state' => ['key' => 'security.admin_mfa_required', 'value' => true],
            'reversible' => true,
        ]);

        $this->actingAs($this->staff(['ops.activity', 'settings.store']), 'admin');
        $this->post('/admin/activity/'.$op->id.'/rollback')->assertRedirect()->assertSessionHas('error');
        $this->assertTrue((bool) ShopSetting::get('security.admin_mfa_required'));
    }

    // ---- R28: impersonation and the seller portal ------------------------------------

    public function test_impersonating_admin_needs_marketplace_permission_for_the_seller_portal(): void
    {
        MarketplaceSettings::setEnabled(true);
        $owner = $this->customer('seller-esc@example.test');
        Seller::query()->forceCreate([
            'customer_id' => $owner->id,
            'store_id' => 1,
            'status' => Seller::STATUS_APPROVED,
            'first_name' => 'Esc',
            'last_name' => 'Seller',
            'shop_name' => 'Esc Shop',
            'shop_slug' => 'esc-shop',
            'profile_name' => 'Esc Shop',
            'email' => 'seller-esc@example.test',
            'phone' => '555-0100',
            'contact_name' => 'Esc Seller',
            'contact_phone' => '555-0100',
            'address_line1' => '1 Test St',
            'city' => 'Austin',
            'postal_code' => '78701',
            'country_code' => 'US',
        ]);

        $this->actingAs($owner, 'customer')->getJson('/api/v1/account/seller/dashboard')->assertOk();

        $support = $this->staff(['customers.customers']);
        $this->actingAs($owner, 'customer')
            ->withSession(['impersonator_admin_id' => $support->id])
            ->getJson('/api/v1/account/seller/dashboard')
            ->assertForbidden();
        $this->withSession(['impersonator_admin_id' => $support->id])
            ->getJson('/api/v1/auth/passkey/register-options')
            ->assertForbidden();

        $marketplace = $this->staff(['customers.customers', 'multivendor.manage']);
        $this->withSession(['impersonator_admin_id' => $marketplace->id])
            ->getJson('/api/v1/account/seller/dashboard')
            ->assertOk();
    }

    // ---- Low ------------------------------------------------------------------------

    public function test_data_transfer_customer_import_needs_customers_permission(): void
    {
        $staff = $this->staff(['settings.manage', 'ops.import']);
        $this->actingAs($staff, 'admin');

        $this->postJson('/api/v1/console/settings/data-transfer/imports', [
            'code' => 'customers',
            'csvContent' => "email,first_name\nvictim@example.test,Mallory\n",
        ])->assertForbidden();

        $allowed = $this->staff(['settings.manage', 'ops.import', 'customers.customers']);
        $this->actingAs($allowed, 'admin');
        $this->postJson('/api/v1/console/settings/data-transfer/imports', [
            'code' => 'customers',
            'csvContent' => "email,first_name\nnew@example.test,New\n",
        ])->assertCreated();
    }

    public function test_admin_email_change_needs_current_password(): void
    {
        $staff = $this->staff(['dashboards.manage']);
        $staff->forceFill(['avatar_path' => 'avatars/x.png', 'first_name' => 'S', 'last_name' => 'T'])->save();
        $this->actingAs($staff, 'admin');

        $payload = ['first_name' => 'S', 'last_name' => 'T', 'email' => 'attacker@example.test'];
        $this->from('/admin/account/edit')->put('/admin/account', $payload)->assertSessionHasErrors('current_password');
        $this->assertNotSame('attacker@example.test', $staff->fresh()->email);

        $this->put('/admin/account', $payload + ['current_password' => 'StaffPass1!'])->assertSessionHasNoErrors();
        $this->assertSame('attacker@example.test', $staff->fresh()->email);
    }

    public function test_console_login_tokens_expire_and_old_tokens_are_refused(): void
    {
        $staff = $this->staff(['dashboards.manage']);
        $this->postJson('/api/v1/console/login', ['email' => $staff->email, 'password' => 'StaffPass1!'])->assertOk();
        $token = PersonalAccessToken::query()->where('tokenable_id', $staff->id)->latest('id')->firstOrFail();
        $this->assertNotNull($token->expires_at);
        $this->assertTrue($token->expires_at->lte(now()->addMinutes(721)));

        config(['sanctum.expiration' => 60]);
        $old = $staff->createToken('old-integration', ['admin:graphql', 'role:admin']);
        $old->accessToken->forceFill(['created_at' => now()->subDays(2)])->save();
        $this->withToken($old->plainTextToken)->getJson('/api/v1/console/get')->assertUnauthorized();
    }

    public function test_upgrade_patch_adds_the_point_of_sale_permission_row(): void
    {
        Permission::query()->where('slug', 'orders.pos')->delete();
        $this->assertFalse(Permission::query()->where('slug', 'orders.pos')->exists());

        $patch = new \Database\Upgrades\V1_1_0_PagePermissions;
        $patch->up();
        $patch->up();

        $this->assertSame(1, Permission::query()->where('slug', 'orders.pos')->count());
        $this->assertContains(
            \Database\Upgrades\V1_1_0_PagePermissions::class,
            array_map(fn ($p) => get_class($p), \App\Domain\Platform\Upgrade\UpgradePatchRegistry::pending('1.0.0', '1.1.0'))
        );
    }
}
