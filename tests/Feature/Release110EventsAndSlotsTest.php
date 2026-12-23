<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Services\InventoryService;
use App\Domain\Checkout\CartEvents;
use App\Domain\Checkout\Services\CartService;
use App\Domain\Customer\Models\Customer;
use App\Domain\Order\Models\Order;
use App\Domain\Plugin\ActionCatalog;
use App\Domain\Plugin\ExtensionCatalog;
use App\Domain\Plugin\Models\InstalledPlugin;
use App\Domain\Plugin\PageDocument;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\Support\ModuleBuses;
use App\Support\Hooks\HookManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Regression tests for the 1.1.0 review: events core never fired and slots it never rendered. */
class Release110EventsAndSlotsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, list<array<string, mixed>>> */
    protected array $fired = [];

    protected function setUp(): void
    {
        parent::setUp();
        HookManager::flush();
        ModuleBuses::flush();
    }

    protected function tearDown(): void
    {
        HookManager::flush();
        ModuleBuses::flush();
        parent::tearDown();
    }

    public function test_slot_names_used_by_bundled_apps_all_exist(): void
    {
        $unknown = [];
        foreach (File::glob(base_path('extensions/*/*/src/*.php')) as $file) {
            preg_match_all("/slots\(\)\s*->\s*on\(\s*'([^']+)'/", (string) file_get_contents($file), $m);
            foreach ($m[1] as $slot) {
                if (! ExtensionCatalog::hasView($slot)) {
                    $unknown[] = basename(dirname($file, 2)).': '.$slot;
                }
            }
        }
        $this->assertSame([], $unknown);
    }

    public function test_widget_blocks_only_load_the_apps_own_assets(): void
    {
        $dir = storage_path('framework/testing/'.uniqid('widget_', true));
        File::ensureDirectoryExists($dir.'/assets');
        File::put($dir.'/assets/w.js', '//');
        File::put($dir.'/assets/w.css', '/**/');

        ModuleBuses::slot($this->manifest($dir, ['storefront.slot', 'storefront.assets']), 'storefront.layout.body_end', fn () => [
            ['type' => 'widget', 'id' => 'demo-mount', 'data' => ['phone' => '+1 555', 'bad key' => 'x'], 'css' => ['assets/w.css'], 'js' => ['assets/w.js', '../secret.js', 'https://evil.test/x.js']],
            ['type' => 'widget', 'id' => 'other-app-mount', 'js' => ['assets/w.js']],
        ]);
        $blocks = ModuleBuses::collectSlots('storefront.layout.body_end');

        $this->assertCount(1, $blocks);
        $this->assertSame('demo-mount', $blocks[0]['id']);
        $this->assertSame(['phone' => '+1 555'], $blocks[0]['data']);
        $this->assertCount(1, $blocks[0]['js']);
        $this->assertStringContainsString('/plugins/acme/demo/assets/w.js', $blocks[0]['js'][0]);
        $this->assertCount(1, $blocks[0]['css']);

        // Without storefront.assets the mount point stays, the files do not load.
        ModuleBuses::flush();
        ModuleBuses::slot($this->manifest($dir, ['storefront.slot']), 'storefront.layout.body_end', fn () => [
            ['type' => 'widget', 'id' => 'demo-mount', 'js' => ['assets/w.js']],
        ]);
        $this->assertSame([], ModuleBuses::collectSlots('storefront.layout.body_end')[0]['js']);

        // A hand-built block cannot point at another app's or an outside script.
        $parsed = PageDocument::blocks([['type' => 'widget', 'id' => 'demo-x', 'js' => ['https://evil.test/a.js', url('/plugins/acme/other/assets/a.js')]]]);
        $this->assertSame([], $parsed[0]['js']);
    }

    public function test_head_blocks_are_limited_to_safe_meta_and_encoded_json_ld(): void
    {
        $blocks = PageDocument::blocks([
            ['type' => 'meta', 'attributes' => ['name' => 'twitter:card', 'content' => 'summary']],
            ['type' => 'meta', 'attributes' => ['http-equiv' => 'refresh', 'content' => '0;url=https://evil.test']],
            ['type' => 'meta', 'attributes' => ['name' => 'viewport', 'content' => 'width=1']],
            ['type' => 'json_ld', 'data' => ['@type' => 'Thing', 'name' => '</script><script>alert(1)</script>']],
            ['type' => 'html', 'html' => '<script>alert(1)</script>'],
        ]);

        $this->assertSame(['type' => 'meta', 'attribute' => 'name', 'key' => 'twitter:card', 'content' => 'summary'], $blocks[0]);
        $this->assertSame('json_ld', $blocks[1]['type']);
        $this->assertStringNotContainsString('</script>', $blocks[1]['json']);
        $this->assertSame('Thing', json_decode($blocks[1]['json'], true)['@type']);
        $this->assertCount(2, $blocks);
    }

    public function test_order_cancel_and_payment_events_fire(): void
    {
        $this->seed();
        $this->listen('action.order.cancel.before', 'action.order.cancel.after', 'action.order.save.after', 'action.payment.captured', 'action.payment.failed');
        $address = ['name' => 'Shop Per', 'line1' => '1 Main St', 'city' => 'Town', 'postal_code' => '10001', 'country_code' => 'US'];
        $order = Order::createTrusted([
            'number' => 'WENTO-TEST-EVENTS',
            'email' => 'shopper@example.com',
            'status' => 'pending',
            'payment_status' => 'pending',
            'currency_code' => 'USD',
            'currency_rate' => 1,
            'subtotal' => 10,
            'tax_total' => 0,
            'shipping_total' => 0,
            'discount_total' => 0,
            'fee_total' => 0,
            'grand_total' => 10,
            'billing_address' => $address,
            'shipping_address' => $address,
        ]);
        $this->fired = [];

        $order->updateTrusted(['payment_status' => 'paid']);
        $this->assertSame((int) $order->id, $this->fired['action.payment.captured'][0]['order_id'] ?? null);

        $order->updateTrusted(['status' => 'cancelled']);
        $this->assertCount(1, $this->fired['action.order.cancel.before'] ?? []);
        $this->assertSame('cancelled', $this->fired['action.order.cancel.after'][0]['status'] ?? null);
        $this->assertGreaterThanOrEqual(2, count($this->fired['action.order.save.after'] ?? []));
        $this->assertArrayNotHasKey('action.payment.failed', $this->fired);
    }

    public function test_cart_removal_fires_and_a_listener_can_keep_the_line(): void
    {
        $this->seed();
        $this->listen('action.cart.add.after', 'action.cart.delete.after');
        $carts = app(CartService::class);
        $cart = $carts->current(null);
        $item = $carts->add($cart, Product::query()->where('sku', 'DEMO-001')->firstOrFail());
        $this->assertSame((int) $item->id, $this->fired['action.cart.add.after'][0]['item_id'] ?? null);

        HookManager::listen('action.cart.delete.before', fn () => ['abort' => 'This item must stay.']);
        try {
            CartEvents::deleteItems((int) $cart->id, $cart->items()->whereKey($item->id));
            $this->fail('The listener could not keep the line.');
        } catch (ValidationException $e) {
            $this->assertSame('This item must stay.', $e->errors()['cart'][0]);
        }
        $this->assertTrue($cart->items()->whereKey($item->id)->exists());

        HookManager::flush();
        $this->listen('action.cart.delete.after');
        $this->assertSame(1, CartEvents::deleteItems((int) $cart->id, $cart->items()->whereKey($item->id)));
        $this->assertSame([(int) $item->id], $this->fired['action.cart.delete.after'][0]['item_ids'] ?? null);
    }

    public function test_password_sign_in_fires_one_login_action(): void
    {
        $this->seed();
        $this->listen('action.customer.login.before', 'action.customer.login.after');
        $customer = Customer::factory()->create(['store_id' => app(\App\Domain\Store\StoreContext::class)->requireId()]);

        $this->postJson('/api/v1/auth/login', ['email' => $customer->email, 'password' => 'password'])->assertOk();

        $this->assertCount(1, $this->fired['action.customer.login.before'] ?? []);
        $this->assertCount(1, $this->fired['action.customer.login.after'] ?? []);
        $this->assertSame((int) $customer->id, $this->fired['action.customer.login.after'][0]['id']);
    }

    public function test_wishlist_category_inventory_and_module_events_fire(): void
    {
        $this->seed();
        $this->listen('action.wishlist.add', 'action.wishlist.remove', 'action.catalog.category.save.after', 'action.inventory.changed', 'module.disable.after');
        $customer = Customer::factory()->create(['store_id' => app(\App\Domain\Store\StoreContext::class)->requireId()]);
        $product = Product::query()->where('sku', 'DEMO-001')->firstOrFail();

        $this->actingAs($customer, 'customer');
        $this->postJson('/api/v1/account/wishlist', ['product_id' => $product->id])->assertOk();
        $this->postJson('/api/v1/account/wishlist', ['product_id' => $product->id])->assertOk();
        $this->assertSame((int) $product->id, $this->fired['action.wishlist.add'][0]['product_id'] ?? null);
        $this->assertSame((int) $product->id, $this->fired['action.wishlist.remove'][0]['product_id'] ?? null);

        $category = Category::query()->firstOrFail();
        $category->touch();
        $this->assertSame((int) $category->id, $this->fired['action.catalog.category.save.after'][0]['id'] ?? null);

        app(InventoryService::class)->record($product, 'adjust', 3, 'test');
        $this->assertSame('adjust', $this->fired['action.inventory.changed'][0]['action'] ?? null);

        $plugin = InstalledPlugin::query()->where('is_enabled', true)->first();
        if ($plugin) {
            $plugin->update(['is_enabled' => false]);
            $this->assertSame($plugin->vendor.'/'.$plugin->name, $this->fired['module.disable.after'][0]['id'] ?? null);
        }

    }

    public function test_imported_product_action_can_be_listened_to(): void
    {
        $this->assertTrue(ActionCatalog::allows('catalog.product.imported'));
    }

    protected function listen(string ...$hooks): void
    {
        foreach ($hooks as $hook) {
            HookManager::listen($hook, function (array $payload) use ($hook) {
                $this->fired[$hook][] = $payload;

                return null;
            });
        }
    }

    /** @param  list<string>  $capabilities */
    protected function manifest(string $dir, array $capabilities): PluginManifest
    {
        return PluginManifest::fromArray([
            'vendor' => 'acme',
            'name' => 'demo',
            'display_name' => 'Demo',
            'version' => '1.0.0',
            'author' => 'test',
            'type' => 'safe',
            'description' => 'test',
            'capabilities' => $capabilities,
        ], $dir, false);
    }
}
