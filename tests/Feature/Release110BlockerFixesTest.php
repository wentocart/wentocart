<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\Product;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderComment;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Ops\Models\WebserviceKey;
use App\Domain\Plugin\HookCatalog;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\Support\ModuleCatalogWrite;
use App\Domain\Plugin\Support\ModuleOrdersWrite;
use App\Domain\Shipping\Models\Shipment;
use App\Models\Admin;
use App\Support\Hooks\HookManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Regression tests for the release blockers found in the 1.1.0 review. */
class Release110BlockerFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        HookManager::flush();
    }

    public function test_storefront_paths_starting_with_m_reach_the_storefront(): void
    {
        $routes = Route::getRoutes();
        foreach (['/men', '/mobile-phones', '/makeup', '/payment-info', '/upcoming', '/author-notes'] as $path) {
            $this->assertSame('storefront', $routes->match(Request::create($path))->getName(), $path);
        }
        $this->assertSame('module.front', $routes->match(Request::create('/m/acme/demo'))->getName());
    }

    public function test_pos_refund_needs_order_permission_and_only_refunds_pos_orders_once(): void
    {
        $route = Route::getRoutes()->getByName('admin.pos.orders.refund');
        $this->assertContains('permission:orders.manage', $route->gatherMiddleware());

        $this->actingAs(Admin::query()->firstOrFail(), 'admin');
        $web = $this->order('WEB-1', 'web');
        $this->postJson('/admin/pos/orders/'.$web->id.'/refund', ['restock' => false])->assertNotFound();

        $pos = $this->order('POS-1', 'pos');
        $this->postJson('/admin/pos/orders/'.$pos->id.'/refund', ['restock' => false])->assertOk();
        $this->assertSame('refunded', $pos->fresh()->payment_status);
        $this->postJson('/admin/pos/orders/'.$pos->id.'/refund', ['restock' => true])->assertStatus(422);
    }

    public function test_imported_order_with_note_gets_a_generated_number_and_a_private_note(): void
    {
        $id = $this->ordersApi()->createImported([
            'email' => 'buyer@example.com',
            'total' => 30,
            'items' => [['name' => 'Mug', 'qty' => 2, 'unit_price' => 15]],
            'note' => 'Imported from ERP',
        ]);

        $order = Order::query()->findOrFail($id);
        $this->assertNotSame('', (string) $order->number);
        $comment = OrderComment::query()->where('order_id', $id)->firstOrFail();
        $this->assertSame('system', $comment->author_type);
        $this->assertSame(OrderComment::VISIBILITY_PRIVATE, $comment->visibility);
        $this->assertSame('Imported from ERP', $comment->body);
    }

    public function test_refund_and_delivery_notes_are_written(): void
    {
        $order = $this->order('NOTE-1', 'web');
        $api = $this->ordersApi();
        $api->noteRefund((int) $order->id, 12.5, 'Damaged');
        $api->noteDelivery((int) $order->id, 'Left at door', 'TRK1', 'UPS');

        $bodies = OrderComment::query()->where('order_id', $order->id)->pluck('body')->all();
        $this->assertContains('Refund noted (12.50): Damaged', $bodies);
        $this->assertContains('Left at door', $bodies);
        $this->assertSame('TRK1', $order->fresh()->fulfillment_details['tracking_number'] ?? null);
    }

    public function test_splitting_a_paid_order_carries_payment_and_tax_to_the_child(): void
    {
        $order = $this->order('SPLIT-1', 'web', 110.0, 10.0);
        $item = $order->items()->firstOrFail();

        $childId = $this->ordersApi()->splitOrder((int) $order->id, [$item->id => 1], 'Backorder');

        $parent = $order->fresh();
        $child = Order::query()->findOrFail($childId);
        $this->assertSame(55.0, (float) $parent->grand_total);
        $this->assertSame(55.0, (float) $child->grand_total);
        $this->assertSame(5.0, (float) $child->tax_total);
        $this->assertSame(0.0, (float) $child->amount_due);
        $this->assertSame('paid', $child->payment_status);
        $this->assertSame(0.0, (float) $parent->amount_due);
    }

    public function test_checkout_totals_listener_cannot_set_grand_total_on_its_own(): void
    {
        $before = ['subtotal' => 100.0, 'discount' => 0.0, 'tax' => 10.0, 'shipping' => 5.0, 'fee_total' => 0.0, 'credit_total' => 0.0, 'grand_total' => 115.0, 'currency' => 'USD', 'cart_id' => 7];

        $forged = HookCatalog::clampFilterResult(HookCatalog::FILTER_CHECKOUT_TOTALS, $before, ['grand_total' => 0.01] + $before);
        $this->assertSame(115.0, $forged['grand_total']);

        $negative = HookCatalog::clampFilterResult(HookCatalog::FILTER_CHECKOUT_TOTALS, $before, ['discount' => -50, 'fee_total' => -5] + $before);
        $this->assertSame(115.0, $negative['grand_total']);

        $fee = HookCatalog::clampFilterResult(HookCatalog::FILTER_CHECKOUT_TOTALS, $before, ['fee_total' => 3.5, 'currency' => 'EUR'] + $before);
        $this->assertSame(118.5, $fee['grand_total']);
        $this->assertSame('USD', $fee['currency']);
    }

    public function test_updating_a_product_through_the_sdk_keeps_its_type(): void
    {
        $product = Product::query()->where('is_enabled', true)->firstOrFail();
        $product->forceFill(['type' => 'virtual'])->save();

        $catalog = new ModuleCatalogWrite($this->manifest(['catalog.write']));
        $catalog->updateProduct((int) $product->id, ['price' => 42]);

        $this->assertSame('virtual', $product->fresh()->type);
        $this->assertSame(42.0, (float) $product->fresh()->price);
    }

    public function test_webservice_order_shipment_note_and_tag_endpoints_work(): void
    {
        $token = $this->webserviceToken(['orders.write', 'catalog.write']);

        $created = $this->withToken($token)->postJson('/api/v1/ws/orders', [
            'email' => 'ws@example.com',
            'number' => 'WS-ORDER-1',
            'grand_total' => 20,
            'billing_address' => ['line1' => '1 Main'],
            'items' => [['name' => 'Cap', 'qty' => 1, 'unit_price' => 20]],
        ])->assertCreated()->json('data');
        $this->withToken($token)->postJson('/api/v1/ws/orders', [
            'email' => 'ws@example.com',
            'number' => 'WS-ORDER-1',
            'grand_total' => 20,
            'billing_address' => ['line1' => '1 Main'],
            'items' => [['name' => 'Cap', 'qty' => 1, 'unit_price' => 20]],
        ])->assertOk();
        $this->assertSame(1, Order::query()->where('number', 'WS-ORDER-1')->count());

        $orderId = (int) $created['id'];
        $this->withToken($token)->postJson("/api/v1/ws/orders/{$orderId}/shipments", [
            'carrier_name' => 'DHL', 'tracking_number' => 'TRK-9',
        ])->assertCreated();
        $this->assertSame('DHL', Shipment::query()->where('order_id', $orderId)->value('carrier'));

        $this->withToken($token)->postJson("/api/v1/ws/orders/{$orderId}/notes", [
            'body' => 'Packed', 'is_customer_visible' => true,
        ])->assertCreated();
        $this->assertSame(OrderComment::VISIBILITY_CUSTOMER, OrderComment::query()->where('order_id', $orderId)->value('visibility'));

        $this->withToken($token)->postJson('/api/v1/ws/tags', ['name' => 'Summer Sale'])->assertCreated();
        $this->withToken($token)->postJson('/api/v1/ws/tags', ['name' => 'Summer Sale'])->assertOk();
    }

    public function test_webservice_remote_image_rejects_private_hosts(): void
    {
        $token = $this->webserviceToken(['catalog.write']);
        $product = Product::query()->firstOrFail();

        $this->withToken($token)->postJson("/api/v1/ws/products/{$product->id}/images", [
            'url' => 'https://127.0.0.1/a.png',
        ])->assertStatus(422);
    }

    protected function order(string $number, string $channel, float $grand = 50.0, float $tax = 0.0): Order
    {
        $order = Order::createTrusted([
            'number' => $number,
            'email' => 'buyer@example.com',
            'status' => 'processing',
            'currency_code' => 'USD',
            'currency_rate' => 1,
            'subtotal' => $grand - $tax,
            'tax_total' => $tax,
            'shipping_total' => 0,
            'discount_total' => 0,
            'grand_total' => $grand,
            'payment_status' => 'paid',
            'amount_paid' => $grand,
            'amount_due' => 0,
            'billing_address' => ['line1' => '1 Main'],
            'shipping_address' => ['line1' => '1 Main'],
            'channel' => $channel,
        ]);
        $product = Product::query()->firstOrFail();
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'sku' => 'SKU-'.$number,
            'name' => 'Item',
            'qty' => 2,
            'unit_price' => round(($grand - $tax) / 2, 2),
            'tax_amount' => $tax,
            'total' => $grand - $tax,
        ]);

        return $order->fresh('items');
    }

    protected function ordersApi(): ModuleOrdersWrite
    {
        return new ModuleOrdersWrite($this->manifest(['orders.write']));
    }

    /** @param  list<string>  $capabilities */
    protected function manifest(array $capabilities): PluginManifest
    {
        $dir = storage_path('framework/testing/'.uniqid('blockers_', true));
        mkdir($dir, 0777, true);
        $raw = [
            'vendor' => 'acme',
            'name' => 'blockers',
            'display_name' => 'Blockers',
            'version' => '1.0.0',
            'author' => 'test',
            'type' => 'safe',
            'description' => 'test',
            'capabilities' => $capabilities,
        ];

        return PluginManifest::fromArray($raw, $dir, false);
    }

    /** @param  list<string>  $scopes */
    protected function webserviceToken(array $scopes): string
    {
        $plain = WebserviceKey::generatePlain();
        WebserviceKey::issue(['name' => 'Blockers', 'scopes' => $scopes, 'allowed_ips' => [], 'is_enabled' => true], $plain);

        return $plain;
    }
}
