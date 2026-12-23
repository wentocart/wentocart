<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\Product;
use App\Domain\Checkout\Services\CartService;
use App\Domain\Customer\Models\Customer;
use App\Domain\Customer\Models\CustomerGroup;
use App\Domain\Customer\Models\Review;
use App\Domain\Localization\Money;
use App\Domain\Marketing\Models\NewsletterSubscriber;
use App\Domain\Order\Models\Order;
use App\Domain\Platform\Upgrade\PlatformMeta;
use App\Domain\Plugin\HookCatalog;
use App\Domain\Plugin\Models\InstalledPlugin;
use App\Domain\Plugin\PluginKernel;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\StructureValidator;
use App\Domain\Plugin\Support\ExtensionLifecycle;
use App\Domain\Plugin\Support\ModuleBuses;
use App\Domain\Plugin\Support\ModuleCatalogWrite;
use App\Domain\Plugin\Support\ModuleMeta;
use App\Domain\Plugin\Support\ModuleOrdersWrite;
use App\Domain\Plugin\Support\ModuleWebhooks;
use App\Domain\Plugin\Support\PluginContext;
use App\Domain\Settings\Models\EmailTemplate;
use App\Domain\Shipping\Models\ShippingMethod;
use App\Domain\Shipping\ShippingQuoteContext;
use App\Support\Hooks\HookManager;
use Database\Upgrades\V1_1_0_ExtensionPlatform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * 1.1.0 phase 6: extension APIs that apps in the catalogue needed from core.
 */
class Release110ExtensionApisTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $dirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        HookManager::flush();
        ModuleBuses::flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            File::deleteDirectory($dir);
        }
        HookManager::flush();
        ModuleBuses::flush();
        parent::tearDown();
    }

    public function test_carriers_get_the_destination_and_the_lines_being_shipped(): void
    {
        $product = Product::query()->where('is_enabled', true)->firstOrFail();
        $cart = app(CartService::class)->current(null);
        app(CartService::class)->add($cart, $product, 2);
        $cart->refresh()->load('items.product');

        $this->app['request']->merge(['shipping_address' => ['country_code' => 'us', 'state' => 'CA', 'city' => 'San Jose', 'postal_code' => '95112', 'line1' => '1 Main St']]);
        $context = ShippingQuoteContext::enrich(['cart_subtotal' => 10], $cart);

        $this->assertSame('US', $context['destination']['country_code']);
        $this->assertSame('95112', $context['destination']['zip']);
        $this->assertSame('CA', $context['state']);
        $this->assertSame('1 Main St', $context['destination']['street']);
        $this->assertCount(1, $context['items']);
        $this->assertSame(2.0, (float) $context['items'][0]['qty']);
        $this->assertSame((string) $product->sku, $context['items'][0]['sku']);
        $this->assertNotSame(
            ShippingQuoteContext::itemsFingerprint($context),
            ShippingQuoteContext::itemsFingerprint(['items' => [['sku' => 'x', 'qty' => 1]]]),
        );
    }

    public function test_shipping_rate_filter_changes_the_price_and_cannot_go_negative(): void
    {
        $method = ShippingMethod::query()->create(['name' => 'Flat', 'code' => 'flat-test', 'type' => 'flat', 'price' => 10, 'is_enabled' => true]);
        HookManager::listen(HookCatalog::FILTER_SHIPPING_RATE, fn (array $p) => ['price' => $p['price'] + 2.5, 'method_id' => 999] + $p);
        $this->assertSame(12.5, $method->quoteFor(50, 1, ['currency_code' => Money::defaultCode()]));

        HookManager::flush();
        HookManager::listen(HookCatalog::FILTER_SHIPPING_RATE, fn (array $p) => ['price' => -5] + $p);
        $this->assertSame(10.0, $method->quoteFor(50, 1, ['currency_code' => Money::defaultCode()]));
        $this->assertTrue(HookCatalog::changesMoney(HookCatalog::FILTER_SHIPPING_RATE));
    }

    public function test_extensions_create_and_move_shipments_within_what_is_left_to_ship(): void
    {
        $order = $this->order(3);
        $item = $order->items()->firstOrFail();
        $api = new ModuleOrdersWrite($this->manifest(['orders.write']));

        $first = $api->createShipment($order->id, ['items' => [['order_item_id' => $item->id, 'qty' => 2]], 'carrier' => 'UPS', 'tracking_number' => '1Z999']);
        try {
            $api->createShipment($order->id, ['items' => [['order_item_id' => $item->id, 'qty' => 2]]]);
            $this->fail('Shipping more than ordered must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Only 1', (string) collect($e->errors())->flatten()->first());
        }
        $second = $api->createShipment($order->id);
        $api->updateShipment($first, ['status' => 'shipped', 'tracking_url' => 'https://track.example/1Z999']);

        try {
            $api->updateShipment($first, ['status' => 'processing']);
            $this->fail('A shipped shipment cannot go back to processing.');
        } catch (ValidationException) {
        }
        try {
            $api->updateShipment($first, ['tracking_url' => 'javascript:alert(1)']);
            $this->fail('Only http(s) tracking links are accepted.');
        } catch (ValidationException) {
        }

        $list = $api->listShipments($order->id);
        $this->assertCount(2, $list);
        $this->assertSame('shipped', $list[0]['status']);
        $this->assertSame('UPS', $list[0]['carrier']);
        $this->assertSame(1, $list[1]['items'][0]['qty']);
        $this->assertNotSame($first, $second);
    }

    public function test_tax_adjustments_are_tax_not_fees(): void
    {
        ModuleBuses::checkoutAdjust($this->manifest(['checkout.adjust']), fn () => [
            ['type' => 'tax', 'code' => 'eco', 'label' => 'Eco levy', 'amount' => 1.5, 'rate' => 2],
            ['type' => 'fee', 'code' => 'handling', 'label' => 'Handling', 'amount' => 3],
        ]);
        $result = ModuleBuses::collectCheckoutAdjustments(['grand_total' => 100]);

        $this->assertSame(1.5, $result['taxes']);
        $this->assertSame(3.0, $result['fees']);
        $this->assertSame('tax', $result['adjustments'][0]['type']);
        $this->assertEquals(2, $result['adjustments'][0]['rate']);

        $product = Product::query()->where('is_enabled', true)->firstOrFail();
        $cart = app(CartService::class)->current(null);
        app(CartService::class)->add($cart, $product, 1);
        $summary = app(CartService::class)->summary($cart->refresh());
        $this->assertContains('Eco levy', array_column($summary['tax_details'], 'label'));
        $this->assertGreaterThanOrEqual(1.5, $summary['tax']);
    }

    public function test_group_prices_are_replaced_and_validated(): void
    {
        $product = Product::query()->firstOrFail();
        $group = CustomerGroup::query()->firstOrFail();
        $api = new ModuleCatalogWrite($this->manifest(['catalog.read', 'catalog.write']));

        $api->replaceGroupPrices($product->id, [
            ['customer_group_id' => $group->id, 'min_qty' => 10, 'price' => 7.5],
            ['customer_group_id' => $group->id, 'price' => 9],
        ]);
        $rows = $api->listGroupPrices($product->id);
        $this->assertCount(2, $rows);
        $this->assertSame(9.0, $rows[0]['price']);

        $this->expectException(ValidationException::class);
        $api->replaceGroupPrices($product->id, [['customer_group_id' => 999999, 'price' => 1]]);
    }

    public function test_product_feed_lists_real_products_in_pages(): void
    {
        $this->requireRepoPath('extensions/weblytic/wtsgooglefeed');
        $api = new ModuleCatalogWrite($this->manifest(['catalog.read']));
        $first = $api->feed(0, 2);

        $this->assertNotEmpty($first['data']);
        $row = $first['data'][0];
        foreach (['id', 'sku', 'title', 'url', 'price', 'currency', 'availability'] as $key) {
            $this->assertArrayHasKey($key, $row);
        }
        $this->assertContains($row['availability'], ['in_stock', 'out_of_stock', 'backorder']);
        if ($first['next_after_id'] !== null) {
            $next = $api->feed($first['next_after_id'], 2);
            $this->assertGreaterThan($first['next_after_id'], $next['data'][0]['id']);
        }

        $controller = file_get_contents(base_path('extensions/weblytic/wtsgooglefeed/src/Http/FeedController.php'));
        $this->assertStringNotContainsString('Classic Cotton Crewneck Tee', (string) $controller);
    }

    public function test_cart_line_meta_reaches_the_order_line(): void
    {
        PlatformMeta::ensure();
        (new V1_1_0_ExtensionPlatform)->up();
        $meta = new ModuleMeta($this->manifest([]));
        $meta->set('cart_item', 41, 'engraving', 'For Sam');
        $meta->set('cart', 7, 'gift_message', 'Happy birthday');

        ModuleMeta::carryOver('cart_item', 41, 'order_item', 99);
        ModuleMeta::carryOver('cart', 7, 'order', 12);

        $this->assertSame('For Sam', $meta->get('order_item', 99, 'engraving'));
        $this->assertSame('Happy birthday', $meta->get('order', 12, 'gift_message'));
    }

    public function test_webhook_endpoint_passes_raw_body_and_headers_and_checks_hmac(): void
    {
        PluginKernel::reset();
        InstalledPlugin::query()->forceCreate([
            'vendor' => 'acme', 'name' => 'hookapp', 'display_name' => 'Hook app', 'version' => '1.0.0',
            'type' => 'safe', 'is_enabled' => true, 'path' => storage_path('framework/testing/none'),
        ]);
        app(PluginKernel::class)->boot();
        $manifest = $this->manifest(['webhooks.receive'], 'hookapp');
        $seen = null;
        (new ModuleWebhooks($manifest))->receive('events', function (array $webhook) use (&$seen) {
            $seen = $webhook;
            if (! ModuleWebhooks::verifyHmac('s3cret', $webhook['body'], (string) ($webhook['headers']['x-signature'] ?? ''))) {
                return ['status' => 401, 'body' => ['message' => 'bad signature']];
            }

            return ['ok' => true, 'event' => $webhook['json']['event'] ?? null];
        });
        $body = '{"event":"delivered"}';

        $this->call('POST', '/api/v1/extensions/acme/hookapp/webhooks/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, 's3cret'),
        ], $body)->assertOk()->assertJson(['ok' => true, 'event' => 'delivered']);
        $this->assertSame($body, $seen['body']);

        $this->call('POST', '/api/v1/extensions/acme/hookapp/webhooks/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => 'sha256=00',
        ], $body)->assertStatus(401);
        $this->postJson('/api/v1/extensions/acme/hookapp/webhooks/missing')->assertNotFound();
        $this->postJson('/api/v1/extensions/acme/other/webhooks/events')->assertNotFound();
        PluginKernel::reset();
    }

    public function test_shipped_mail_templates_language_files_and_lifecycle(): void
    {
        $manifest = $this->manifest(['mail.send'], 'loyal');
        File::ensureDirectoryExists($manifest->path.'/mail');
        File::ensureDirectoryExists($manifest->path.'/lang');
        File::put($manifest->path.'/mail/points-earned.json', json_encode(['name' => 'Points earned', 'subject' => 'You earned points', 'body' => '<p>Hi {{customer_name}}</p><script>x</script>']));
        File::put($manifest->path.'/lang/en.json', json_encode(['points' => 'You have :points points', 'only_en' => 'English']));
        File::put($manifest->path.'/lang/de.json', json_encode(['points' => 'Sie haben :points Punkte']));

        ExtensionLifecycle::syncMailTemplates($manifest);
        $template = EmailTemplate::query()->where('code', 'loyal.points-earned')->firstOrFail();
        $this->assertStringNotContainsString('<script', $template->body);
        $template->forceFill(['subject' => 'Edited by merchant'])->save();
        ExtensionLifecycle::syncMailTemplates($manifest);
        $this->assertSame('Edited by merchant', $template->fresh()->subject);

        $ctx = new PluginContext($manifest);
        $this->assertSame('Sie haben 5 Punkte', $ctx->t('points', ['points' => 5], 'de'));
        $this->assertSame('English', $ctx->t('only_en', [], 'de_AT'));
        $this->assertSame('missing.key', $ctx->t('missing.key'));

        ExtensionLifecycle::uninstalling($manifest);
        $this->assertFalse(EmailTemplate::withoutGlobalScopes()->where('code', 'loyal.points-earned')->exists());

        // Packages may ship lang/ and mail/ (JSON only).
        File::put($manifest->path.'/mail/run.php', '<?php');
        try {
            (new \ReflectionMethod(StructureValidator::class, 'assertTopLevel'))->invoke(app(StructureValidator::class), $manifest->path, $manifest);
            $this->fail('PHP in mail/ must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('only contain .json', (string) collect($e->errors())->flatten()->first());
        }
    }

    public function test_review_and_newsletter_events_and_discount_filter(): void
    {
        $events = [];
        foreach (['action.review.status.after', 'action.newsletter.subscribe.after', 'action.newsletter.unsubscribe.after'] as $hook) {
            HookManager::listen($hook, function (array $p) use (&$events, $hook) {
                $events[] = [$hook, $p];

                return null;
            });
        }
        $review = Review::query()->create(['product_id' => Product::query()->value('id'), 'guest_name' => 'Ann', 'rating' => 5, 'title' => 'Great', 'body' => 'Nice', 'status' => 'pending']);
        $review->forceFill(['status' => 'approved'])->save();
        $sub = NewsletterSubscriber::query()->create(['email' => 'news@example.test', 'is_subscribed' => true]);
        $sub->forceFill(['is_subscribed' => false])->save();

        $names = array_column($events, 0);
        $this->assertSame(2, count(array_keys($names, 'action.review.status.after')));
        $this->assertSame('pending', $events[1][1]['from']);
        $this->assertContains('action.newsletter.subscribe.after', $names);
        $this->assertContains('action.newsletter.unsubscribe.after', $names);

        $this->assertSame(['eligible' => false, 'rule_id' => 1], HookCatalog::clampFilterResult(HookCatalog::FILTER_DISCOUNT_ELIGIBLE, ['eligible' => true, 'rule_id' => 1], ['eligible' => false, 'rule_id' => 1]));
        $this->assertFalse(HookCatalog::clampFilterResult(HookCatalog::FILTER_DISCOUNT_ELIGIBLE, ['eligible' => false, 'rule_id' => 1], ['eligible' => true])['eligible']);
    }

    private function order(int $qty): Order
    {
        $product = Product::query()->where('is_enabled', true)->firstOrFail();
        $customer = Customer::factory()->create();
        $order = Order::createTrusted([
            'number' => 'T-'.uniqid(), 'customer_id' => $customer->id, 'email' => $customer->email, 'status' => 'processing',
            'currency_code' => 'USD', 'subtotal' => 30, 'grand_total' => 30, 'payment_status' => 'paid',
            'billing_address' => ['line1' => 'x'], 'shipping_address' => ['line1' => 'x'],
        ]);
        $order->items()->create(['product_id' => $product->id, 'sku' => $product->sku, 'name' => 'Item', 'qty' => $qty, 'unit_price' => 10, 'total' => 10 * $qty]);

        return $order;
    }

    /**
     * @param  list<string>  $capabilities
     */
    private function manifest(array $capabilities, string $name = 'apis'): PluginManifest
    {
        $dir = storage_path('framework/testing/'.uniqid('p6_', true));
        File::ensureDirectoryExists($dir);
        $this->dirs[] = $dir;

        return PluginManifest::fromArray([
            'vendor' => 'acme', 'name' => $name, 'display_name' => 'Acme '.$name, 'version' => '1.0.0',
            'author' => 'test', 'type' => 'safe', 'description' => 'test', 'capabilities' => $capabilities,
        ], $dir, false);
    }
}
