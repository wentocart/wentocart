<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\Product;
use App\Domain\Checkout\CheckoutSnapshot;
use App\Domain\Checkout\Models\Cart;
use App\Domain\Checkout\Services\CartService;
use App\Domain\Customer\Models\Customer;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\ShopReturn;
use App\Domain\Order\Services\ShopReturnService;
use App\Domain\Payment\CheckoutLifecycle;
use App\Domain\Payment\Contracts\PaymentGateway;
use App\Domain\Payment\Contracts\PreparesCheckoutPayment;
use App\Domain\Payment\Contracts\VerifiesCheckoutPayment;
use App\Domain\Payment\Models\PaymentCheckout;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Payment\PaymentCaptureResult;
use App\Domain\Payment\PaymentCheckoutResult;
use App\Domain\Payment\PaymentGatewayRegistry;
use App\Domain\Payment\PaymentVerificationResult;
use App\Domain\Promo\Models\DiscountRule;
use App\Domain\Settings\ShopSetting;
use App\Domain\Shipping\Models\ShippingMethod;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MoneyIntegritySecurityTest extends TestCase
{
    use RefreshDatabase;

    // ---- M16: discounts never apply to gift cards -------------------------------------

    protected function giftCardProduct(): Product
    {
        $this->actingAs(Admin::query()->firstOrFail(), 'admin');
        $this->post('/admin/products', $this->withProductCategories([
            'type' => 'gift_card',
            'name' => 'Sec Gift Card',
            'slug' => 'sec-gift-card',
            'sku' => 'SEC-GC',
            'price' => 500,
            'is_enabled' => true,
            'gift_card' => [
                'amount_type' => 'fixed',
                'delivery_method' => 'email',
                'validity_type' => 'never',
                'allow_online_redemption' => true,
                'allow_partial_redemption' => true,
                'usage_type' => 'multiple',
            ],
            'gift_card_amounts' => [
                ['value' => 500, 'selling_price' => 500, 'is_enabled' => true, 'position' => 0],
            ],
        ]))->assertProductSaveRedirect();

        return Product::query()->where('sku', 'SEC-GC')->firstOrFail();
    }

    public function test_cart_discount_never_lands_on_gift_card_line(): void
    {
        $this->seed();
        $gift = $this->giftCardProduct();
        $demo = Product::query()->where('sku', 'DEMO-001')->firstOrFail();
        DiscountRule::query()->create([
            'name' => '20 off everything', 'apply_as' => 'cart', 'action' => 'percent', 'value' => 20,
            'priority' => 1, 'stop_further' => false, 'is_enabled' => true,
        ]);

        $carts = app(CartService::class);
        $cart = Cart::query()->create(['session_id' => 'sec-gc-mixed']);
        $amountId = (int) $gift->giftCardAmounts()->value('id');
        $giftItem = $carts->add($cart, $gift, 1, [], [], null, ['fixed_amount_id' => $amountId, 'recipient_email' => 'r@example.test']);
        $demoItem = $carts->add($cart, $demo, 1);

        $totals = $carts->summary($cart->fresh());
        $lines = collect($totals['lines'])->keyBy('cart_item_id');
        $this->assertSame(0.0, (float) $lines[$giftItem->id]['discount_share']);
        $this->assertSame(500.0, (float) $lines[$giftItem->id]['taxable']);
        $demoTotal = (float) $lines[$demoItem->id]['line_total'];
        $this->assertEqualsWithDelta(round($demoTotal * 0.2, 2), (float) $totals['discount'], 0.01);
    }

    public function test_coupon_on_gift_card_only_cart_gives_no_discount(): void
    {
        $this->seed();
        $gift = $this->giftCardProduct();
        DiscountRule::query()->create([
            'name' => '20 off cards', 'apply_as' => 'cart', 'action' => 'percent', 'value' => 20,
            'priority' => 1, 'stop_further' => false, 'is_enabled' => true,
        ]);

        $carts = app(CartService::class);
        $cart = Cart::query()->create(['session_id' => 'sec-gc-only']);
        $carts->add($cart, $gift, 1, [], [], null, ['fixed_amount_id' => (int) $gift->giftCardAmounts()->value('id'), 'recipient_email' => 'r@example.test']);

        $totals = $carts->summary($cart->fresh());
        $this->assertSame(0.0, (float) $totals['discount']);
        $this->assertEqualsWithDelta(500.0, (float) $totals['subtotal'], 0.01);
    }

    // ---- M17: group pack pricing only for whole packs ----------------------------------

    /** @return array{group: Product, shirt: Product, jeans: Product} */
    protected function packGroup(): array
    {
        $this->actingAs(Admin::query()->firstOrFail(), 'admin');
        ShopSetting::put('inventory.enabled', false);
        $make = function (string $sku, float $price): Product {
            $this->post('/admin/products', $this->withProductCategories([
                'type' => 'simple', 'name' => $sku, 'slug' => strtolower($sku), 'sku' => $sku,
                'price' => $price, 'manage_stock' => false, 'is_enabled' => true, 'available_for_order' => true,
            ]))->assertProductSaveRedirect();

            return Product::query()->where('sku', $sku)->firstOrFail();
        };
        $shirt = $make('SEC-PACK-A', 100);
        $jeans = $make('SEC-PACK-B', 100);
        $this->post('/admin/products', $this->withProductCategories([
            'type' => 'group', 'name' => 'Sec Pack', 'slug' => 'sec-pack', 'sku' => 'SEC-PACK',
            'price' => 0, 'selection_mode' => 'all', 'pricing_mode' => 'sum_discount',
            'pricing_discount_type' => 'percent', 'pricing_discount_value' => 50,
            'is_enabled' => true, 'available_for_order' => true,
            'components' => [
                ['id' => $shirt->id, 'quantity' => 1, 'qty_editable' => false, 'is_required' => true, 'default_selected' => true],
                ['id' => $jeans->id, 'quantity' => 1, 'qty_editable' => false, 'is_required' => true, 'default_selected' => true],
            ],
        ]))->assertProductSaveRedirect();
        $group = Product::query()->where('sku', 'SEC-PACK')->firstOrFail();
        auth('admin')->logout();

        return compact('group', 'shirt', 'jeans');
    }

    protected function addPack(Product $group, Product $shirt, Product $jeans): void
    {
        $this->postJson('/api/v1/cart', [
            'product_id' => $group->id,
            'qty' => 1,
            'components' => [['product_id' => $shirt->id, 'qty' => 1], ['product_id' => $jeans->id, 'qty' => 1]],
        ])->assertOk();
    }

    public function test_group_pack_price_is_dropped_when_a_component_is_removed_or_qty_raised(): void
    {
        $this->seed();
        ['group' => $group, 'shirt' => $shirt, 'jeans' => $jeans] = $this->packGroup();
        $carts = app(CartService::class);

        $this->addPack($group, $shirt, $jeans);
        $cart = Cart::query()->latest('id')->firstOrFail();
        $this->assertEqualsWithDelta(100.0, (float) $carts->summary($cart)['subtotal'], 0.01);

        // Two whole packs keep the pack price.
        $this->addPack($group, $shirt, $jeans);
        $this->assertEqualsWithDelta(200.0, (float) $carts->summary($cart->fresh())['subtotal'], 0.01);

        // Raising one component past the pack ratio: normal prices.
        $shirtLine = $cart->items()->where('product_id', $shirt->id)->firstOrFail();
        $carts->updateQty($cart->fresh(), (int) $shirtLine->id, 20);
        $this->assertEqualsWithDelta(20 * 100 + 2 * 100, (float) $carts->summary($cart->fresh())['subtotal'], 0.01);

        // Removing the other component: normal price.
        $cart->items()->where('product_id', $jeans->id)->delete();
        $carts->updateQty($cart->fresh(), (int) $shirtLine->id, 1);
        $this->assertEqualsWithDelta(100.0, (float) $carts->summary($cart->fresh())['subtotal'], 0.01);
    }

    // ---- M18: returns cannot inflate refunds -------------------------------------------

    /** @return array{customer: Customer, order: Order, item: \App\Domain\Order\Models\OrderItem} */
    protected function paidOrder(): array
    {
        $customer = Customer::factory()->create();
        $product = Product::query()->where('sku', 'DEMO-001')->firstOrFail();
        $order = Order::createTrusted([
            'number' => 'SEC-RMA-1', 'customer_id' => $customer->id, 'email' => $customer->email,
            'status' => 'delivered', 'currency_code' => 'USD', 'subtotal' => 100, 'tax_total' => 0,
            'shipping_total' => 0, 'discount_total' => 0, 'grand_total' => 100, 'payment_status' => 'paid',
            'billing_address' => ['first_name' => 'A', 'line1' => '1 Main', 'city' => 'Town', 'country_code' => 'US'],
            'shipping_address' => ['first_name' => 'A', 'line1' => '1 Main', 'city' => 'Town', 'country_code' => 'US'],
        ]);
        $item = $order->items()->create([
            'product_id' => $product->id, 'sku' => $product->sku, 'name' => 'Demo', 'qty' => 2,
            'unit_price' => 50, 'total' => 100,
        ]);

        return ['customer' => $customer, 'order' => $order->fresh(), 'item' => $item];
    }

    public function test_duplicate_return_lines_are_merged_and_capped(): void
    {
        $this->seed();
        ['customer' => $customer, 'order' => $order, 'item' => $item] = $this->paidOrder();

        $row = app(ShopReturnService::class)->request($customer, $order, [
            ['order_item_id' => $item->id, 'qty' => 2],
            ['order_item_id' => $item->id, 'qty' => 2],
            ['order_item_id' => $item->id, 'qty' => 2],
        ], ['reason' => 'dup']);

        $this->assertCount(1, $row->items);
        $this->assertSame(2.0, (float) $row->items->first()->qty);
        $this->assertEqualsWithDelta(100.0, (float) $row->refund_total, 0.01);
    }

    public function test_parallel_return_cannot_claim_units_held_by_an_open_return(): void
    {
        $this->seed();
        ['customer' => $customer, 'order' => $order, 'item' => $item] = $this->paidOrder();
        $returns = app(ShopReturnService::class);

        $returns->request($customer, $order, [['order_item_id' => $item->id, 'qty' => 2]], ['reason' => 'first']);

        try {
            $returns->request($customer, $order->fresh(), [['order_item_id' => $item->id, 'qty' => 2]], ['reason' => 'second']);
            $this->fail('A second return for the same units must be refused.');
        } catch (ValidationException) {
            $this->assertSame(1, ShopReturn::query()->where('order_id', $order->id)->count());
        }
    }

    public function test_refund_is_capped_at_what_is_still_refundable(): void
    {
        $this->seed();
        ShopSetting::put('returns.refund_method', 'voucher');
        ['customer' => $customer, 'order' => $order, 'item' => $item] = $this->paidOrder();
        $returns = app(ShopReturnService::class);

        $row = $returns->request($customer, $order, [['order_item_id' => $item->id, 'qty' => 2]], ['reason' => 'x']);
        // Simulate an inflated legacy / tampered return row.
        $row->update(['refund_total' => 5000]);
        if ($row->status === ShopReturn::STATUS_REQUESTED) {
            $row = $returns->approve($row);
        }
        $row = $returns->refund($row);

        $this->assertEqualsWithDelta(100.0, (float) $row->refund_total, 0.01);
        $this->assertEqualsWithDelta(100.0, (float) $order->fresh()->refunded_total, 0.01);
        $this->assertSame(2.0, (float) $item->fresh()->returned_qty);
    }

    // ---- M19: payment-first sessions are bound to cart, amount and currency ------------

    protected function fakePaymentFirstGateway(): object
    {
        $gateway = new class implements PaymentGateway, PreparesCheckoutPayment, VerifiesCheckoutPayment
        {
            public ?float $reportAmount = null;

            public function driver(): string
            {
                return 'secpf';
            }

            public function checkoutLifecycle(): CheckoutLifecycle
            {
                return CheckoutLifecycle::PaymentFirst;
            }

            public function capture(Order $order, array $payload = []): PaymentCaptureResult
            {
                return PaymentCaptureResult::paid();
            }

            public function supportsTransactionalCapture(): bool
            {
                return false;
            }

            public function prepareCheckoutPayment(CheckoutSnapshot $snapshot, PaymentCheckout $session): PaymentCheckoutResult
            {
                return PaymentCheckoutResult::requiresAction($session->token);
            }

            public function verifyCheckoutPayment(CheckoutSnapshot $snapshot, PaymentCheckout $session, array $paymentProof): PaymentVerificationResult
            {
                // Like a real provider: reports what the original payment charged.
                return PaymentVerificationResult::paid(
                    'pi_'.$session->token,
                    $paymentProof,
                    [],
                    $this->reportAmount ?? (float) $session->amount,
                    (string) $session->currency_code,
                );
            }
        };
        app(PaymentGatewayRegistry::class)->register($gateway);

        return $gateway;
    }

    /** @return array<string, mixed> */
    protected function checkoutPayload(PaymentMethod $method): array
    {
        $shipping = ShippingMethod::query()->where('is_enabled', true)->firstOrFail();
        $address = ['first_name' => 'Ada', 'last_name' => 'B', 'line1' => '1 Main', 'city' => 'Austin', 'state' => 'TX', 'postal_code' => '78701', 'country_code' => 'US'];

        return [
            'email' => 'pf-sec@example.test',
            'payment_method_id' => $method->id,
            'shipping_method_id' => $shipping->id,
            'billing_address' => $address,
            'shipping_address' => $address,
        ];
    }

    protected function startPaymentFirst(): array
    {
        $this->seed();
        $gateway = $this->fakePaymentFirstGateway();
        $method = PaymentMethod::query()->create(['code' => 'secpf', 'name' => 'Sec PF', 'driver' => 'secpf', 'is_enabled' => true, 'position' => 99]);
        $product = Product::query()->where('sku', 'DEMO-001')->firstOrFail();
        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();
        $start = $this->postJson('/api/v1/checkout', $this->checkoutPayload($method))->assertOk();
        $token = (string) $start->json('session_token');
        $this->assertNotSame('', $token);

        return [$gateway, $method, $product, $token];
    }

    public function test_payment_first_refuses_to_fulfil_a_cart_changed_after_payment(): void
    {
        [, , $product, $token] = $this->startPaymentFirst();
        $before = Order::query()->count();

        // Shopper pays for 1 unit, then grows the cart before finalising.
        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 5])->assertOk();

        $this->postJson('/api/v1/checkout/finalize', ['session_token' => $token, 'payment_proof' => ['ok' => true]])
            ->assertStatus(422);
        $this->assertSame($before, Order::query()->count());
    }

    public function test_payment_first_refuses_a_payment_for_a_different_amount(): void
    {
        [$gateway, , , $token] = $this->startPaymentFirst();
        $before = Order::query()->count();
        $gateway->reportAmount = 0.5;

        $this->postJson('/api/v1/checkout/finalize', ['session_token' => $token, 'payment_proof' => ['ok' => true]])
            ->assertStatus(422);
        $this->assertSame($before, Order::query()->count());
    }

    public function test_payment_first_fulfils_an_unchanged_cart(): void
    {
        [, , , $token] = $this->startPaymentFirst();
        $before = Order::query()->count();

        $this->postJson('/api/v1/checkout/finalize', ['session_token' => $token, 'payment_proof' => ['ok' => true]])
            ->assertCreated();
        $this->assertSame($before + 1, Order::query()->count());
    }
}
