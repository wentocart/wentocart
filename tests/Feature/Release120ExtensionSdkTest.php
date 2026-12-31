<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Services\InventoryService;
use App\Domain\Checkout\Models\Cart;
use App\Domain\Customer\Models\Customer;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Platform\Upgrade\UpgradePatchRegistry;
use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\Support\PluginContext;
use App\Domain\Promo\Models\DiscountRule;
use App\Domain\Security\CspPolicyRegistry;
use App\Domain\Settings\DocumentCommerceSettings;
use App\Domain\Settings\ShopSetting;
use App\Support\Hooks\HookManager;
use Database\Upgrades\V1_2_0_ExtensionVouchers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

/** 1.2.0 SDK: vouchers of extensions, order date and deletion, old carts, unused pictures, microphone. */
class Release120ExtensionSdkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    protected function tearDown(): void
    {
        HookManager::flush();
        parent::tearDown();
    }

    /** @param  list<string>|null  $capabilities */
    private function app(string $name, ?array $capabilities = null): PluginContext
    {
        return new PluginContext(PluginManifest::fromArray([
            'vendor' => 'acme', 'name' => $name, 'version' => '1.0.0', 'type' => 'certified',
            'capabilities' => $capabilities ?? [
                Capabilities::DISCOUNTS_WRITE, Capabilities::DISCOUNTS_READ, Capabilities::ORDERS_WRITE, Capabilities::ORDERS_DATE,
                Capabilities::ORDERS_DELETE, Capabilities::MEDIA_CLEAN, Capabilities::CARTS_READ, Capabilities::CARTS_WRITE,
            ],
        ], sys_get_temp_dir()));
    }

    private function order(): Order
    {
        $address = ['first_name' => 'B', 'line1' => '1 Main', 'city' => 'Town', 'country_code' => 'US'];
        $order = Order::createTrusted([
            'number' => 'S120-'.strtoupper(uniqid()), 'email' => 'buyer@example.test', 'status' => 'pending', 'currency_code' => 'USD',
            'subtotal' => 20, 'grand_total' => 20, 'payment_status' => 'pending', 'billing_address' => $address, 'shipping_address' => $address,
        ]);
        OrderItem::query()->create(['order_id' => $order->id, 'sku' => 'S-1', 'name' => 'Thing', 'qty' => 2, 'unit_price' => 10, 'total' => 20]);

        return $order->fresh();
    }

    public function test_upgrade_patch_is_registered_and_idempotent(): void
    {
        (new V1_2_0_ExtensionVouchers)->up();
        (new V1_2_0_ExtensionVouchers)->up();
        $this->assertTrue(Schema::hasColumn('discount_rules', 'extension'));
        $this->assertContains(V1_2_0_ExtensionVouchers::class, array_map(get_class(...), UpgradePatchRegistry::pending('1.1.0', '1.2.0')));
    }

    public function test_an_extension_manages_only_its_own_vouchers(): void
    {
        $mine = $this->app('one')->discounts();
        $other = $this->app('two')->discounts();
        $voucher = $mine->create(['name' => 'Birthday', 'action' => 'percent', 'value' => 10, 'prefix' => 'BDAY-', 'max_uses' => 1]);

        $this->assertMatchesRegularExpression('/^BDAY-[A-Z2-9]{8}$/', $voucher['code']);
        $this->assertTrue($voucher['is_live']);
        $this->assertNull($other->find($voucher['id']));
        $this->assertNull($other->findByCode($voucher['code']));
        $this->assertFalse($other->delete($voucher['id']));
        $this->assertTrue($other->codeTaken(strtolower($voucher['code'])));
        $this->assertSame(15.0, $mine->update($voucher['id'], ['value' => 15])['value']);
        $mine->setEnabled($voucher['id'], false);
        $this->assertFalse($mine->find($voucher['id'])['is_live']);
        $this->assertTrue($mine->delete($voucher['id']));

        $merchant = DiscountRule::query()->create(['name' => 'Shop', 'apply_as' => 'coupon', 'code' => 'SHOP10', 'action' => 'percent', 'value' => 10, 'is_enabled' => true]);
        $this->assertNull($mine->find((int) $merchant->id));
        $this->assertFalse($mine->delete((int) $merchant->id));
        $this->expectException(ValidationException::class);
        $mine->create(['name' => 'Copy', 'action' => 'percent', 'value' => 5, 'code' => 'SHOP10']);
    }

    public function test_many_codes_are_different(): void
    {
        $codes = $this->app('one')->discounts()->createMany(['name' => 'Mass', 'action' => 'amount', 'value' => 5, 'prefix' => 'M'], 50);
        $this->assertCount(50, array_unique(array_column($codes, 'code')));
    }

    public function test_a_use_can_be_given_back_once(): void
    {
        $discounts = $this->app('one')->discounts();
        $voucher = $discounts->create(['name' => 'Once', 'action' => 'percent', 'value' => 10, 'max_uses' => 1]);
        $order = $this->order();
        DB::table('discount_redemptions')->insert(['discount_rule_id' => $voucher['id'], 'order_id' => $order->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('discount_rules')->where('id', $voucher['id'])->update(['used_count' => 1]);

        $this->assertFalse($discounts->find($voucher['id'])['is_live']);
        $this->assertSame((int) $order->id, $discounts->uses($voucher['id'])[0]['order_id']);
        $this->assertTrue($discounts->giveBack($voucher['id'], (int) $order->id));
        $this->assertTrue($discounts->find($voucher['id'])['is_live']);
        $this->assertFalse($discounts->giveBack($voucher['id'], (int) $order->id));
    }

    public function test_every_door_needs_its_capability(): void
    {
        $app = $this->app('plain', [Capabilities::ORDERS_WRITE]);
        $id = (int) $this->order()->id;
        foreach ([
            fn () => $app->discounts()->create(['name' => 'x', 'value' => 5]), fn () => $app->discounts()->shopCodes(),
            fn () => $app->orders()->setPlacedAt($id, '2026-01-01 10:00'), fn () => $app->orders()->delete($id), fn () => $app->media()->pictures(),
        ] as $i => $call) {
            try {
                $call();
                $this->fail('Door '.$i.' was open.');
            } catch (InvalidArgumentException $problem) {
                $this->assertStringContainsString('did not declare', $problem->getMessage());
            }
        }
        $this->assertNotNull(Order::query()->find($id));
    }

    public function test_order_date_moves_but_never_into_the_future(): void
    {
        $orders = $this->app('one')->orders();
        $order = $this->order();
        $this->assertSame((string) $order->created_at, $orders->setPlacedAt((int) $order->id, '2025-11-02 10:15'));
        $this->assertSame('2025-11-02 10:15:00', (string) $order->fresh()->created_at);
        $this->expectException(ValidationException::class);
        $orders->setPlacedAt((int) $order->id, now()->addDays(2)->format('Y-m-d H:i'));
    }

    public function test_a_deleted_order_comes_back_exactly_and_only_once(): void
    {
        $orders = $this->app('one')->orders();
        $id = (int) $this->order()->id;
        $row = (array) DB::table('orders')->find($id);
        $lines = DB::table('order_items')->where('order_id', $id)->get()->toArray();

        $done = $orders->delete($id);
        $this->assertFalse(DB::table('orders')->where('id', $id)->exists());
        $this->assertFalse(DB::table('order_items')->where('order_id', $id)->exists());
        $this->assertStringNotContainsString('buyer@example.test', $done['archive']);

        $this->assertSame($id, $orders->restoreDeleted($done['archive']));
        $this->assertEquals($row, (array) DB::table('orders')->find($id));
        $this->assertEquals($lines, DB::table('order_items')->where('order_id', $id)->get()->toArray());
        $this->expectException(ValidationException::class);
        $orders->restoreDeleted($done['archive']);
    }

    public function test_an_extension_can_stop_a_deletion(): void
    {
        $id = (int) $this->order()->id;
        HookManager::listen('action.order.delete.before', fn (array $payload): array => ['abort' => 'Keep it.'] + $payload);
        try {
            $this->app('one')->orders()->delete($id);
            $this->fail('The order was deleted.');
        } catch (ValidationException) {
            $this->assertTrue(DB::table('orders')->where('id', $id)->exists());
        }
    }

    public function test_old_carts_are_found_and_deleted(): void
    {
        $carts = $this->app('one')->carts();
        $old = DB::table('carts')->insertGetId(['session_id' => 'old', 'created_at' => now()->subDays(90), 'updated_at' => now()->subDays(90)]);
        $new = DB::table('carts')->insertGetId(['session_id' => 'new', 'created_at' => now(), 'updated_at' => now()]);
        $ids = array_column($carts->old(60), 'id');
        $this->assertContains($old, $ids);
        $this->assertNotContains($new, $ids);
        $this->assertTrue($carts->delete($old));
        $this->assertFalse($carts->delete($old));
        $this->assertNotNull(Cart::query()->find($new));
    }

    public function test_only_unused_pictures_can_be_moved_away(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $disk = Storage::disk('public');
        foreach (['unusedPicture0123456789', 'usedPicture0123456789'] as $name) {
            $disk->put('catalog/lab/'.$name.'.webp', 'x');
            touch($disk->path('catalog/lab/'.$name.'.webp'), time() - 7200);
        }
        $customer = Customer::query()->first() ?? Customer::query()->create(['name' => 'P', 'email' => 'p@example.test', 'password' => 'Password123']);
        DB::table('customers')->where('id', $customer->id)->update(['name' => 'catalog/lab/usedPicture0123456789.webp']);

        $media = $this->app('one')->media();
        $keys = array_column($media->pictures('catalog'), 'key');
        $this->assertContains('catalog/lab/unusedPicture0123456789', $keys);
        $this->assertNotContains('catalog/lab/usedPicture0123456789', $keys);
        $this->assertSame([], $media->trashPictures(['catalog/lab/usedPicture0123456789', '../../.env']));

        $moved = $media->trashPictures(['catalog/lab/unusedPicture0123456789'])['catalog/lab/unusedPicture0123456789'];
        $this->assertFalse($disk->exists('catalog/lab/unusedPicture0123456789.webp'));
        $this->assertFalse($this->app('two')->media()->restorePicture($moved['trash']));
        $this->assertTrue($media->restorePicture($moved['trash']));
        $this->assertTrue($disk->exists('catalog/lab/unusedPicture0123456789.webp'));
    }

    public function test_the_microphone_stays_closed_without_a_voice_extension(): void
    {
        $this->assertFalse(CspPolicyRegistry::extensionWants('microphone'));
        $this->assertStringContainsString('microphone=()', (string) $this->get('/')->headers->get('Permissions-Policy'));
        $manifest = PluginManifest::fromArray(['vendor' => 'acme', 'name' => 'ar', 'version' => '1.0.0', 'type' => 'certified', 'capabilities' => [Capabilities::SECURITY_CSP],
            'browser_permissions' => ['camera', 'geolocation', 'usb']], sys_get_temp_dir());
        $this->assertSame(['camera', 'geolocation'], $manifest->browserPermissions);
    }

    public function test_outside_calls_send_patch_xml_and_files_and_return_headers(): void
    {
        Http::fake(fn () => Http::response('{"ok":true}', 200, ['Link' => '<https://example.com/2>; rel="next"']));
        $http = $this->app('one', [Capabilities::HTTP_OUTBOUND])->http();
        $url = 'https://example.com/api?page=2';

        $this->assertSame('<https://example.com/2>; rel="next"', $http->request('PATCH', $url, ['json' => ['a' => 1]])['headers']['link']);
        $http->request('POST', $url, ['body' => '<a/>', 'content_type' => 'text/xml']);
        $http->request('POST', $url, ['files' => [['name' => 'image', 'contents' => 'BYTES', 'filename' => '../a.png']], 'form' => ['model' => 'm']]);
        $http->request('GET', $url, ['query' => ['q' => 'x']]);

        Http::assertSent(fn ($request) => $request->method() === 'PATCH' && $request->body() === '{"a":1}');
        Http::assertSent(fn ($request) => $request->body() === '<a/>' && $request->header('Content-Type') === ['text/xml']);
        Http::assertSent(fn ($request) => $request->isMultipart() && str_contains($request->body(), 'filename="a.png"') && str_contains($request->body(), 'name="model"'));
        Http::assertSent(fn ($request) => $request->url() === $url.'&q=x');

        $this->expectException(InvalidArgumentException::class);
        $http->request('POST', $url, ['json' => [], 'body' => 'x']);
    }

    public function test_options_variants_and_their_stock(): void
    {
        $catalog = $this->app('one', [Capabilities::CATALOG_READ, Capabilities::CATALOG_WRITE])->catalog();
        $c = $catalog->upsertAttributeValue('Cup size', 'C');
        $plus = $catalog->upsertAttributeValue('Cup size', 'C+');
        $this->assertNotSame($c['value_id'], $plus['value_id']);
        $this->assertSame($c, $catalog->upsertAttributeValue('Cup size', 'C'));

        $id = $catalog->createProduct(['name' => 'Lab', 'sku' => 'LAB-V', 'price' => 10, 'stock_qty' => 1]);
        $row = fn (array $value, string $sku, float $stock): array => ['attribute_value_ids' => [$value['value_id']], 'sku' => $sku, 'price' => 10, 'stock_qty' => $stock, 'manage_stock' => true, 'is_enabled' => true];
        $catalog->replaceProductCombinations($id, [['attribute_id' => $c['attribute_id'], 'value_ids' => [$c['value_id'], $plus['value_id']]]], [$row($c, 'V-C', 5), $row($plus, 'V-CP', 3)]);
        $variants = $catalog->listProductCombinations($id);
        $this->assertSame(['C', 'C+'], array_map(fn (array $variant) => $variant['attributes'][0]['value_name'], $variants));

        $catalog->updateStock($id, 7.25, $variants[0]['id']);
        $this->assertSame(10.25, (float) Product::query()->findOrFail($id)->stock_qty);
        $this->expectException(ValidationException::class);
        $catalog->updateStock($id, 1, 999999);
    }

    public function test_decimal_stock_and_the_warehouse_stay_in_line(): void
    {
        $catalog = $this->app('one', [Capabilities::CATALOG_READ, Capabilities::CATALOG_WRITE])->catalog();
        $id = $catalog->createProduct(['name' => 'Cloth', 'sku' => 'LAB-M', 'price' => 10, 'stock_qty' => 5]);
        $inventory = app(InventoryService::class);
        $inventory->setLocationQty(Product::query()->findOrFail($id), $inventory->defaultWarehouse(), 5);

        $catalog->updateStock($id, 50);
        $catalog->updateProduct($id, ['stock_qty' => 2.5]);
        $catalog->updateProduct($id, ['is_enabled' => true]);

        $this->assertSame(2.5, (float) Product::query()->findOrFail($id)->stock_qty);
        $this->assertSame(2.5, (float) DB::table('warehouse_stocks')->where('product_id', $id)->sum('qty'));
    }

    public function test_an_order_of_another_channel_is_booked_once_and_never_mails_the_buyer(): void
    {
        Mail::fake();
        $app = $this->app('one', [Capabilities::CATALOG_READ, Capabilities::CATALOG_WRITE, Capabilities::ORDERS_READ, Capabilities::ORDERS_WRITE]);
        $id = $app->catalog()->createProduct(['name' => 'Cloth', 'sku' => 'LAB-I', 'price' => 10, 'stock_qty' => 3]);
        $stock = fn (): float => (float) Product::query()->findOrFail($id)->stock_qty;
        $input = ['email' => 'buyer@example.test', 'number' => 'AMZ-1', 'total' => 20, 'discount' => 3, 'fee' => 1, 'currency_rate' => 0.9, 'paid' => true,
            'placed_at' => '2025-01-02 10:00:00', 'book_stock' => true, 'items' => [['product_id' => $id, 'name' => 'Cloth', 'qty' => 4.5, 'unit_price' => 5]]];

        $orderId = $app->orders()->createImported($input);
        $this->assertSame($orderId, $app->orders()->createImported($input));
        $order = Order::query()->findOrFail($orderId);
        $this->assertSame(['2025-01-02 10:00:00', 3.0, 1.0, 0.9], [$order->created_at->format('Y-m-d H:i:s'), (float) $order->discount_total, (float) $order->fee_total, (float) $order->currency_rate]);
        $this->assertSame(-1.5, $stock());

        $app->orders()->setStatusQuiet($orderId, 'cancelled', str_repeat('long ', 100));
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(3.0, $stock());
        $this->assertSame(0, DB::table('email_logs')->where('to_email', 'buyer@example.test')->count());

        $old = $app->orders()->createImported(['book_stock' => false, 'number' => 'AMZ-2'] + $input);
        $app->orders()->setStatusQuiet($old, 'cancelled');
        $this->assertSame(3.0, $stock());
    }

    public function test_an_unpaid_imported_order_is_left_alone_by_the_timeout(): void
    {
        ShopSetting::put('orders.auto_cancel_unpaid', true);
        $id = $this->app('one', [Capabilities::ORDERS_WRITE])->orders()->createImported(['email' => 'b@example.test', 'number' => 'OLD-1', 'total' => 5, 'placed_at' => '2020-01-01']);
        $this->artisan('wento:orders-cancel-unpaid');
        $this->assertSame('pending', Order::query()->findOrFail($id)->status);
    }

    public function test_an_extension_formats_the_invoice_number_but_not_twice_the_same(): void
    {
        $format = 'GST/26-27/1';
        HookManager::listen('filter.invoice.number', function (array $payload) use (&$format): array {
            return ['number' => $format] + $payload;
        });
        $this->assertSame('GST/26-27/1', DocumentCommerceSettings::formatInvoiceNumber($this->order()));
        $this->assertNotSame('GST/26-27/1', DocumentCommerceSettings::formatInvoiceNumber($this->order()));
        $format = '<b>';
        $this->assertStringNotContainsString('<', DocumentCommerceSettings::formatInvoiceNumber($this->order()));
    }
}
