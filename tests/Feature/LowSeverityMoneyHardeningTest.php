<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\Product;
use App\Domain\Customer\Models\Customer;
use App\Domain\Customer\Models\LoyaltyMovement;
use App\Domain\Customer\Services\LoyaltyService;
use App\Domain\Marketplace\MarketplaceSettings;
use App\Domain\Marketplace\Models\Seller;
use App\Domain\Marketplace\Models\SellerEarning;
use App\Domain\Marketplace\Models\SellerOrder;
use App\Domain\Marketplace\Models\SellerProduct;
use App\Domain\Marketplace\Services\SellerEarningAvailabilityService;
use App\Domain\Marketplace\Services\SellerService;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Services\PaymentRefundService;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\Support\ModuleBuses;
use App\Domain\Plugin\Support\ModuleCheckout;
use App\Domain\Settings\ShopSetting;
use App\Domain\Shipping\Models\ShippingMethod;
use App\Models\Admin;
use App\Support\Hooks\HookManager;
use PHPUnit\Framework\Attributes\Test;

class LowSeverityMoneyHardeningTest extends MarketplaceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        HookManager::flush();
        ModuleBuses::flush();
    }

    // ---------------------------------------------------------------
    // 1. Loyalty reversal on refund / cancellation
    // ---------------------------------------------------------------

    /** @return array{0: Customer, 1: Order} */
    protected function loyaltyOrder(string $number, float $grand = 100): array
    {
        ShopSetting::put('loyalty.enabled', true);
        ShopSetting::put('loyalty.earn_percent', 10);

        $customer = Customer::factory()->create();
        $order = Order::createTrusted([
            'number' => $number,
            'customer_id' => $customer->id,
            'email' => $customer->email,
            'status' => 'processing',
            'currency_code' => 'USD',
            'currency_rate' => 1,
            'subtotal' => $grand,
            'tax_total' => 0,
            'shipping_total' => 0,
            'discount_total' => 0,
            'fee_total' => 0,
            'grand_total' => $grand,
            'payment_status' => 'paid',
            'amount_paid' => $grand,
            'amount_due' => 0,
            'billing_address' => ['line1' => '1 Main'],
            'shipping_address' => ['line1' => '1 Main'],
        ]);

        // Opening balance from elsewhere, then points earned and spent on this order.
        LoyaltyMovement::query()->create([
            'customer_id' => $customer->id, 'points' => 50, 'type' => LoyaltyMovement::TYPE_ADJUST, 'reference' => 'opening',
        ]);
        app(LoyaltyService::class)->earn($customer, $order);
        LoyaltyMovement::query()->create([
            'customer_id' => $customer->id, 'points' => -20, 'type' => LoyaltyMovement::TYPE_REDEEM,
            'reference' => 'order:'.$number, 'order_id' => $order->id,
        ]);

        return [$customer, $order->fresh()];
    }

    #[Test]
    public function full_gateway_refund_reverses_earned_points_and_restores_spent_points_once(): void
    {
        $this->seed();
        [$customer, $order] = $this->loyaltyOrder('LOY-FULL-1');
        $loyalty = app(LoyaltyService::class);
        $this->assertSame(40, $loyalty->balance($customer)); // 50 + 10 - 20

        app(PaymentRefundService::class)->refundAmount($order, 100);

        // -10 earned, +20 spent back.
        $this->assertSame(50, $loyalty->balance($customer));

        // Idempotent: re-running the sync or refunding again changes nothing.
        $loyalty->syncOrderRefund($order->fresh());
        app(PaymentRefundService::class)->refundAmount($order->fresh(), 100);
        $this->assertSame(50, $loyalty->balance($customer));
    }

    #[Test]
    public function partial_refunds_reverse_earned_points_proportionally(): void
    {
        $this->seed();
        [$customer, $order] = $this->loyaltyOrder('LOY-PART-1');
        $loyalty = app(LoyaltyService::class);

        // Return-style refund written through the model (observer path).
        $order->refunded_total = 50;
        $order->payment_status = 'partially_refunded';
        $order->save();

        $this->assertSame(35, $loyalty->balance($customer)); // 40 - 5, spent points stay spent
        $order->fresh()->save();
        $loyalty->syncOrderRefund($order->fresh());
        $this->assertSame(35, $loyalty->balance($customer));

        $order = $order->fresh();
        $order->refunded_total = 100;
        $order->payment_status = 'refunded';
        $order->save();

        $this->assertSame(50, $loyalty->balance($customer)); // remaining 5 earned reversed, 20 spent restored
    }

    #[Test]
    public function cancelling_an_order_gives_back_spent_points(): void
    {
        $this->seed();
        [$customer, $order] = $this->loyaltyOrder('LOY-CANCEL-1');

        $order->updateTrusted(['status' => 'cancelled']);

        $this->assertSame(50, app(LoyaltyService::class)->balance($customer));
    }

    #[Test]
    public function reversal_never_pushes_balance_below_zero_and_is_noted_on_the_order(): void
    {
        $this->seed();
        [$customer, $order] = $this->loyaltyOrder('LOY-NEG-1');
        // Customer spends everything else on another order.
        LoyaltyMovement::query()->create([
            'customer_id' => $customer->id, 'points' => -40, 'type' => LoyaltyMovement::TYPE_REDEEM, 'reference' => 'order:OTHER',
        ]);
        $loyalty = app(LoyaltyService::class);
        $this->assertSame(0, $loyalty->balance($customer));

        $order->refunded_total = 50;
        $order->payment_status = 'partially_refunded';
        $order->save();

        $this->assertSame(0, $loyalty->balance($customer));
        $this->assertTrue($order->statusHistories()->where('comment', 'like', 'Loyalty:%')->exists());
        // The shortfall is accounted for: a later sync does not claw it back.
        LoyaltyMovement::query()->create([
            'customer_id' => $customer->id, 'points' => 30, 'type' => LoyaltyMovement::TYPE_ADJUST, 'reference' => 'later',
        ]);
        $loyalty->syncOrderRefund($order->fresh());
        $this->assertSame(30, $loyalty->balance($customer));
    }

    // ---------------------------------------------------------------
    // 2. Deposit (due_now) orders and seller earnings
    // ---------------------------------------------------------------

    protected function manifest(array $capabilities): PluginManifest
    {
        $dir = storage_path('framework/testing/'.uniqid('lowmoney_', true));
        mkdir($dir, 0777, true);
        file_put_contents($dir.'/app.json', json_encode([
            'vendor' => 'acme',
            'name' => 'deposit',
            'display_name' => 'Deposit',
            'version' => '1.0.0',
            'author' => 'test',
            'type' => 'safe',
            'description' => 'test',
            'capabilities' => $capabilities,
        ]));

        return PluginManifest::fromArray(
            json_decode((string) file_get_contents($dir.'/app.json'), true, 512, JSON_THROW_ON_ERROR),
            $dir,
            false
        );
    }

    #[Test]
    public function deposit_order_is_not_partial_before_the_deposit_is_paid(): void
    {
        $this->seed();
        (new ModuleCheckout($this->manifest(['checkout.adjust'])))->adjust(fn () => [
            ['type' => 'due_now', 'code' => 'deposit', 'label' => 'Deposit', 'amount' => 5],
        ]);

        $product = Product::query()->where('is_enabled', true)->whereNull('seller_id')->firstOrFail();
        $product->update(['manage_stock' => false]);
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Pat Buyer', 'email' => 'deposit@example.com',
            'password' => 'Password123', 'password_confirmation' => 'Password123',
        ])->assertOk();
        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();
        $payment = PaymentMethod::query()->whereNull('seller_id')->where('is_enabled', true)
            ->where(fn ($q) => $q->whereNull('driver')->orWhere('driver', 'offline'))->firstOrFail();
        $shipping = ShippingMethod::query()->whereNull('seller_id')->where('is_enabled', true)->firstOrFail();
        $address = ['first_name' => 'Pat', 'line1' => '1 Main', 'city' => 'Austin', 'state' => 'TX', 'postal_code' => '78701', 'country_code' => 'US'];
        $this->postJson('/api/v1/checkout', [
            'email' => 'deposit@example.com',
            'payment_method_id' => $payment->id,
            'shipping_method_id' => $shipping->id,
            'billing_address' => $address,
            'shipping_address' => $address,
        ])->assertCreated();

        $order = Order::query()->latest('id')->firstOrFail();
        $this->assertSame(5.0, (float) ($order->payment_details['due_now'] ?? 0));
        $this->assertSame('pending', $order->payment_status);
        $this->assertSame(0.0, (float) $order->amount_paid);
    }

    #[Test]
    public function partially_paid_seller_order_does_not_release_earnings_until_fully_paid(): void
    {
        $this->seed();
        MarketplaceSettings::save([
            'auto_approve_products' => true,
            'earning_release_mode' => SellerEarningAvailabilityService::MODE_ON_DELIVERY,
        ]);
        [$seller, $owner, $product] = $this->sellerWithProduct('dep-seller@example.com', 'dep-shop', 'Lamp', 80);

        $this->postJson('/api/v1/auth/logout');
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Pat Buyer', 'email' => 'dep-buyer@example.com',
            'password' => 'Password123', 'password_confirmation' => 'Password123',
        ])->assertOk();
        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();
        $payment = PaymentMethod::query()->whereNull('seller_id')->where('is_enabled', true)->firstOrFail();
        $shipping = ShippingMethod::query()->whereNull('seller_id')->where('is_enabled', true)->firstOrFail();
        $address = ['first_name' => 'Pat', 'line1' => '1 Main', 'city' => 'Austin', 'state' => 'TX', 'postal_code' => '78701', 'country_code' => 'US'];
        $this->postJson('/api/v1/checkout', [
            'email' => 'dep-buyer@example.com',
            'payment_method_id' => $payment->id,
            'shipping_method_id' => $shipping->id,
            'billing_address' => $address,
            'shipping_address' => $address,
        ])->assertCreated();

        $order = Order::query()->latest('id')->firstOrFail();
        // Only the deposit has been paid.
        $order->updateTrusted(['payment_status' => 'partial', 'amount_paid' => 20, 'amount_due' => (float) $order->grand_total - 20]);
        $sellerOrder = SellerOrder::query()->where('seller_id', $seller->id)->firstOrFail();
        $sellerOrder->forceFill(['payment_status' => 'partial'])->save();

        $this->postJson('/api/v1/auth/logout');
        $this->actingAs($owner, 'customer');
        $shipmentId = $this->postJson('/api/v1/account/seller/orders/'.$sellerOrder->id.'/shipments', [
            'tracking_number' => 'TRK-DEP',
        ])->assertCreated()->json('shipment.id');
        $this->postJson('/api/v1/account/seller/shipments/'.$shipmentId.'/ship', ['tracking_number' => 'TRK-DEP'])->assertOk();
        $this->postJson('/api/v1/account/seller/shipments/'.$shipmentId.'/deliver')->assertOk();

        $this->assertSame('completed', $sellerOrder->fresh()->status);
        $this->assertSame(SellerEarning::STATUS_PENDING, SellerEarning::query()->where('seller_order_id', $sellerOrder->id)->value('status'));

        // Balance paid: earnings are released now that the order is fully paid.
        app(SellerService::class)->markOrderPaid($order->fresh());
        $this->assertSame(SellerEarning::STATUS_AVAILABLE, SellerEarning::query()->where('seller_order_id', $sellerOrder->id)->value('status'));
    }

    // ---------------------------------------------------------------
    // 3. Catalog offers must not target another seller's product
    // ---------------------------------------------------------------

    /** @return array{0: Seller, 1: Customer, 2: Product} */
    protected function sellerWithProduct(string $email, string $slug, string $name, float $price = 100): array
    {
        $this->postJson('/api/v1/auth/logout');
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Owner '.$slug, 'email' => $email,
            'password' => 'Password123', 'password_confirmation' => 'Password123',
        ])->assertOk();
        $owner = Customer::query()->where('email', $email)->firstOrFail();
        $this->postJson('/api/v1/account/seller/apply', [
            'first_name' => 'Ada', 'last_name' => 'Seller',
            'shop_name' => $slug.' Shop', 'shop_slug' => $slug, 'profile_name' => $slug,
            'email' => str_replace('@', '.shop@', $email), 'phone' => '+1 555 0100',
            'contact_name' => 'Ada Seller', 'contact_phone' => '+1 555 0100',
            'address_line1' => '12 Market Street', 'city' => 'Austin', 'postal_code' => '78701',
            'country_code' => 'US', 'description' => 'Goods',
        ])->assertCreated();
        $seller = Seller::query()->where('customer_id', $owner->id)->firstOrFail();
        $this->actingAs(Admin::query()->first(), 'admin')
            ->post('/admin/multivendor/seller-requests/'.$seller->id.'/review', ['action' => 'approve'])
            ->assertRedirect();
        \Illuminate\Support\Facades\Auth::guard('admin')->logout();

        $this->actingAs($owner, 'customer');
        $this->postJson('/api/v1/account/seller/products', [
            'name' => $name,
            'sku' => 'sku-'.substr(md5($slug.$name), 0, 6),
            'price' => $price,
            'stock_qty' => 20,
            'is_enabled' => true,
        ])->assertCreated();
        $product = Product::query()->where('seller_id', $seller->id)->latest('id')->firstOrFail();
        SellerProduct::query()->where('product_id', $product->id)->update([
            'approval_status' => SellerProduct::STATUS_APPROVED,
            'is_enabled' => true,
        ]);
        $product->update(['is_enabled' => true, 'available_for_order' => true, 'manage_stock' => true]);

        return [$seller->fresh(), $owner, $product->fresh()];
    }

    #[Test]
    public function seller_cannot_create_catalog_offers_on_another_sellers_product(): void
    {
        $this->seed();
        MarketplaceSettings::save([
            'seller_can_assign_product' => true,
            'auto_approve_products' => true,
            'subscription_plans_enabled' => false,
        ]);
        [, , $victimProduct] = $this->sellerWithProduct('victim@example.com', 'victim-shop', 'Vase', 40);
        [$attacker, $attackerOwner] = $this->sellerWithProduct('attacker@example.com', 'attacker-shop', 'Bowl', 40);
        $platform = Product::query()->create([
            'type' => 'simple', 'sku' => 'PLAT-OFFER-1', 'price' => 30, 'stock_qty' => 10,
            'is_enabled' => true, 'seller_id' => null,
        ]);

        $this->postJson('/api/v1/auth/logout');
        $this->actingAs($attackerOwner, 'customer');

        $this->postJson('/api/v1/account/seller/catalog-offers', [
            'product_id' => $victimProduct->id, 'price' => 1, 'condition' => 'new',
        ])->assertNotFound();

        $bulk = $this->postJson('/api/v1/account/seller/catalog-offers/bulk', [
            'product_ids' => [$victimProduct->id, $platform->id], 'price' => 25,
        ])->assertOk();
        $this->assertSame(1, $bulk->json('data.created'));
        $this->assertSame('not_found', collect($bulk->json('data.errors'))->firstWhere('productId', $victimProduct->id)['error'] ?? null);

        $this->assertFalse(SellerProduct::query()
            ->where('seller_id', $attacker->id)
            ->where('product_id', $victimProduct->id)
            ->exists());
        $this->assertTrue(SellerProduct::query()
            ->where('seller_id', $attacker->id)
            ->where('product_id', $platform->id)
            ->where('is_catalog_offer', true)
            ->exists());
    }
}
