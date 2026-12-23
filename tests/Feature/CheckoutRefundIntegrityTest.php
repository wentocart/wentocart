<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\GiftCard;
use App\Domain\Catalog\Models\InventoryMovement;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Services\GiftCardService;
use App\Domain\Catalog\Services\InventoryService;
use App\Domain\Checkout\Models\CartItem;
use App\Domain\Checkout\CheckoutSnapshot;
use App\Domain\Checkout\Services\CheckoutService;
use App\Domain\Customer\Models\Customer;
use App\Domain\Marketplace\Services\SellerService;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Services\PaymentRefundService;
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
use App\Domain\Security\WebhookIdempotency;
use App\Domain\Shipping\Models\ShippingMethod;
use App\Domain\Subscription\Models\CustomerSubscription;
use App\Domain\Subscription\Models\ProductSubscriptionPlan;
use App\Domain\Subscription\Models\SubscriptionPlan;
use App\Domain\Subscription\Services\SubscriptionBilling;
use Database\Upgrades\V1_1_0_CheckoutIntegritySchema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Second review: R7 (double finalize), R16 (refund side effects), R20 (payment
 * method eligibility at placement), R27 (plan change edits paid lines), R29
 * (inventory dedupe per line) and two low items (webhook idempotency, raw
 * exception messages).
 */
class CheckoutRefundIntegrityTest extends TestCase
{
    use RefreshDatabase;

    /** Provider reference the fake payment-first gateway reports; null = per session. */
    public static ?string $fixedReference = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::$fixedReference = null;
    }

    // ---- R7 ---------------------------------------------------------------

    #[Test]
    public function finalize_reads_and_locks_the_session_inside_the_order_transaction(): void
    {
        $this->seed();
        $method = $this->paymentFirstMethod();
        $token = $this->startPaymentFirstCheckout($method);

        $baseLevel = DB::transactionLevel();
        $levels = [];
        DB::listen(function ($query) use (&$levels): void {
            if (str_contains($query->sql, 'payment_checkouts') && str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                $levels[] = DB::transactionLevel();
            }
        });

        $this->postJson('/api/v1/checkout/finalize', ['session_token' => $token, 'payment_proof' => ['ok' => true]])->assertCreated();

        $this->assertNotEmpty($levels);
        // Every read of the session (including the first status check) happens inside the transaction.
        $this->assertGreaterThan($baseLevel, min($levels));
    }

    #[Test]
    public function a_provider_payment_held_by_another_session_cannot_fulfil_a_second_order(): void
    {
        $this->seed();
        $method = $this->paymentFirstMethod();
        self::$fixedReference = 'pi_shared_r7';

        // Session A was paid with pi_shared_r7 but its order is not written yet
        // (the other request is still running, or fulfilment failed).
        $tokenA = $this->startPaymentFirstCheckout($method);
        PaymentCheckout::query()->where('token', $tokenA)->update([
            'status' => 'paid_unfulfilled',
            'provider_reference' => 'pi_shared_r7',
        ]);

        $this->flushSession();
        $tokenB = $this->startPaymentFirstCheckout($method, 'r7-b@example.test');
        $orders = Order::query()->count();

        $this->postJson('/api/v1/checkout/finalize', ['session_token' => $tokenB, 'payment_proof' => ['ok' => true]])
            ->assertStatus(422)
            ->assertJsonPath('errors.payment.0', 'This payment has already been used for an order.');

        $this->assertSame($orders, Order::query()->count());
    }

    #[Test]
    public function provider_reference_is_unique_in_the_schema(): void
    {
        $this->seed();
        $method = PaymentMethod::query()->firstOrFail();
        $row = fn (string $token) => [
            'token' => $token, 'cart_id' => 1, 'payment_method_id' => $method->id, 'driver' => 'x',
            'status' => 'paid', 'amount' => 1, 'currency_code' => 'USD', 'provider_reference' => 'pi_dup',
        ];
        DB::table('payment_checkouts')->insert($row('tok-1'));

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::table('payment_checkouts')->insert($row('tok-2'));
    }

    #[Test]
    public function upgrade_patch_releases_duplicate_references_and_adds_the_unique_key(): void
    {
        $this->seed();
        // Simulate a 1.0.x shop: plain index, duplicates present.
        Schema::table('payment_checkouts', function (Blueprint $t): void {
            $t->dropUnique('payment_checkouts_provider_reference_unique');
            $t->index('provider_reference', 'payment_checkouts_provider_reference_index');
        });
        $method = PaymentMethod::query()->firstOrFail();
        $base = ['cart_id' => 1, 'payment_method_id' => $method->id, 'driver' => 'x', 'status' => 'paid', 'amount' => 1, 'currency_code' => 'USD'];
        $first = DB::table('payment_checkouts')->insertGetId($base + ['token' => 'u1', 'provider_reference' => 'pi_old']);
        $owner = DB::table('payment_checkouts')->insertGetId($base + ['token' => 'u2', 'provider_reference' => 'pi_old', 'order_id' => 4242, 'status' => 'fulfilled']);
        $blank = DB::table('payment_checkouts')->insertGetId($base + ['token' => 'u3', 'provider_reference' => '']);
        DB::table('payment_checkouts')->insertGetId($base + ['token' => 'u4', 'provider_reference' => '']);

        (new V1_1_0_CheckoutIntegritySchema)->up();
        (new V1_1_0_CheckoutIntegritySchema)->up(); // idempotent

        $this->assertSame('pi_old', DB::table('payment_checkouts')->where('id', $owner)->value('provider_reference'));
        $this->assertNull(DB::table('payment_checkouts')->where('id', $first)->value('provider_reference'));
        $this->assertSame('pi_old', json_decode((string) DB::table('payment_checkouts')->where('id', $first)->value('meta'), true)['duplicate_provider_reference']);
        $this->assertNull(DB::table('payment_checkouts')->where('id', $blank)->value('provider_reference'));
        $unique = collect(Schema::getIndexes('payment_checkouts'))
            ->first(fn ($i) => $i['columns'] === ['provider_reference']);
        $this->assertTrue((bool) ($unique['unique'] ?? false));
    }

    #[Test]
    public function a_failed_fulfilment_keeps_the_paid_unfulfilled_state(): void
    {
        $this->seed();
        $method = $this->paymentFirstMethod();
        $token = $this->startPaymentFirstCheckout($method);

        $this->app->bind(CheckoutService::class, FailingFulfilmentCheckoutService::class);
        $this->withoutExceptionHandling();
        try {
            $this->postJson('/api/v1/checkout/finalize', ['session_token' => $token, 'payment_proof' => ['ok' => true]]);
            $this->fail('Fulfilment should have failed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('order write failed', $e->getMessage());
        }

        $session = PaymentCheckout::query()->where('token', $token)->firstOrFail();
        $this->assertSame('paid_unfulfilled', $session->status);
        $this->assertSame('pi_'.$token, $session->provider_reference);
        $this->assertNull($session->order_id);
    }

    // ---- R16 --------------------------------------------------------------

    #[Test]
    public function a_full_service_refund_cancels_issued_cards_and_runs_seller_and_subscription_steps(): void
    {
        $this->seed();
        $order = $this->paidOrder(150);
        $card = $this->issuedCard($order, 100);

        $seller = $this->spy(SellerService::class);
        $subs = $this->spy(SubscriptionBilling::class);

        app(PaymentRefundService::class)->refundAmount($order, 150, 'console refund');

        $this->assertSame('refunded', $order->fresh()->payment_status);
        $this->assertSame('cancelled', $card->fresh()->status);
        $seller->shouldHaveReceived('markOrderRefunded')->once();
        $subs->shouldHaveReceived('handleSignupOrderClosed')->once();
    }

    #[Test]
    public function a_partial_service_refund_takes_the_refunded_share_off_issued_cards_once(): void
    {
        $this->seed();
        $order = $this->paidOrder(200);
        $card = $this->issuedCard($order, 100);
        $card->update(['current_balance' => 80]); // 20 already spent

        app(PaymentRefundService::class)->refundAmount($order, 50, 'partial'); // 25% of the order

        $card->refresh();
        $this->assertSame('partially_refunded', $order->fresh()->payment_status);
        $this->assertEqualsWithDelta(55.0, (float) $card->current_balance, 0.001); // 80 - 25% of 100
        $this->assertSame('active', $card->status);

        // Running the side effects again for the same refunded total changes nothing.
        app(GiftCardService::class)->handleOrderPartiallyRefunded($order->fresh());
        $this->assertEqualsWithDelta(55.0, (float) $card->fresh()->current_balance, 0.001);

        // A second partial refund (cumulative 75%) takes only the new share.
        app(PaymentRefundService::class)->refundAmount($order, 100, 'partial 2');
        $this->assertEqualsWithDelta(5.0, (float) $card->fresh()->current_balance, 0.001);
    }

    // ---- R20 --------------------------------------------------------------

    #[Test]
    public function payment_methods_hidden_from_the_list_cannot_be_used_to_place_an_order(): void
    {
        $this->seed();
        $base = ['driver' => 'offline', 'is_enabled' => true, 'position' => 90];
        $ruled = PaymentMethod::query()->create($base + ['code' => 'r20rule', 'name' => 'Only for customer 987654']);
        $ruled->forceFill(['rules' => ['customer_ids' => [987654]]])->save();
        $otherSeller = PaymentMethod::query()->create($base + ['code' => 'r20seller', 'name' => 'Seller method']);
        $otherSeller->forceFill(['seller_id' => 424242])->save();
        $deadExtension = PaymentMethod::query()->create($base + ['code' => 'r20ext', 'name' => 'Removed extension', 'config' => ['extension' => 'acme/not-installed']]);

        $product = Product::query()->where('sku', 'DEMO-001')->firstOrFail();
        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();

        $listed = collect($this->getJson('/api/v1/checkout/options')->assertOk()->json('payment_methods'))->pluck('id')->all();
        $shipping = ShippingMethod::query()->where('is_enabled', true)->firstOrFail();
        $orders = Order::query()->count();

        foreach ([$ruled, $otherSeller, $deadExtension] as $method) {
            $this->assertNotContains($method->id, $listed);
            $this->postJson('/api/v1/checkout', [
                'email' => 'r20@example.test', 'payment_method_id' => $method->id, 'shipping_method_id' => $shipping->id,
                'billing_address' => $this->address(), 'shipping_address' => $this->address(),
            ])->assertStatus(422)->assertJsonPath('message', 'Payment method is unavailable.');
        }
        $this->assertSame($orders, Order::query()->count());

        // A listed method still places the order.
        $this->postJson('/api/v1/checkout', [
            'email' => 'r20@example.test', 'payment_method_id' => $listed[0], 'shipping_method_id' => $shipping->id,
            'billing_address' => $this->address(), 'shipping_address' => $this->address(),
        ])->assertSuccessful();
        $this->assertSame($orders + 1, Order::query()->count());
    }

    #[Test]
    public function a_country_rule_is_checked_against_the_order_address_when_placing(): void
    {
        $this->seed();
        $de = \App\Domain\Localization\Models\Country::query()->where('code', 'DE')->value('id');
        if (! $de) {
            $this->markTestSkipped('No DE country seeded.');
        }
        $method = PaymentMethod::query()->create(['driver' => 'offline', 'is_enabled' => true, 'position' => 90, 'code' => 'r20de', 'name' => 'Germany only']);
        $method->forceFill(['rules' => ['country_ids' => [(int) $de]]])->save();

        $product = Product::query()->where('sku', 'DEMO-001')->firstOrFail();
        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();
        $shipping = ShippingMethod::query()->where('is_enabled', true)->firstOrFail();

        // A loose country_code=DE next to a US address does not unlock the method.
        $this->postJson('/api/v1/checkout', [
            'email' => 'r20@example.test', 'payment_method_id' => $method->id, 'shipping_method_id' => $shipping->id,
            'country_code' => 'DE', 'billing_address' => $this->address(), 'shipping_address' => $this->address(),
        ])->assertStatus(422)->assertJsonPath('message', 'Payment method is unavailable.');
    }

    // ---- R27 --------------------------------------------------------------

    #[Test]
    public function changing_plan_never_edits_the_paid_line_and_renewals_bill_the_new_price_with_tax(): void
    {
        $this->seed();
        $customer = Customer::factory()->create(['email' => 'r27@example.test']);
        $planA = SubscriptionPlan::query()->create(['code' => 'R27A', 'name' => 'A', 'cycle' => 1, 'frequency' => 'month', 'price' => 20, 'is_enabled' => true, 'duration' => 0]);
        $planB = SubscriptionPlan::query()->create(['code' => 'R27B', 'name' => 'B', 'cycle' => 1, 'frequency' => 'month', 'price' => 45, 'is_enabled' => true, 'duration' => 0]);
        $product = Product::query()->create(['type' => 'subscription', 'sku' => 'R27-SUB', 'price' => 20, 'manage_stock' => false, 'is_enabled' => true, 'subscription_enabled' => true]);
        ProductSubscriptionPlan::query()->create(['product_id' => $product->id, 'subscription_plan_id' => $planA->id, 'price' => 20, 'is_enabled' => true]);
        ProductSubscriptionPlan::query()->create(['product_id' => $product->id, 'subscription_plan_id' => $planB->id, 'price' => 45, 'is_enabled' => true]);
        $order = Order::createTrusted([
            'number' => 'R27-'.uniqid(), 'customer_id' => $customer->id, 'email' => $customer->email,
            'status' => 'pending', 'currency_code' => 'USD', 'subtotal' => 20, 'tax_total' => 2, 'grand_total' => 22,
            'payment_status' => 'pending', 'amount_due' => 22,
            'billing_address' => $this->address(), 'shipping_address' => $this->address(),
        ]);
        $item = OrderItem::query()->create([
            'order_id' => $order->id, 'product_id' => $product->id, 'subscription_plan_id' => $planA->id,
            'sku' => $product->sku, 'name' => 'Subscription', 'qty' => 1, 'unit_price' => 20, 'total' => 20,
            'tax_rate' => 10, 'tax_amount' => 2,
        ]);
        $order->updateTrusted(['payment_status' => 'paid', 'amount_paid' => 22, 'amount_due' => 0, 'status' => 'processing']);
        $billing = app(SubscriptionBilling::class);
        $billing->startFromOrder($order->fresh());
        $sub = CustomerSubscription::query()->where('order_item_id', $item->id)->firstOrFail();

        $billing->changePlan($sub, (int) $planB->id);

        $item->refresh();
        $this->assertSame(20.0, (float) $item->unit_price);
        $this->assertSame(20.0, (float) $item->total);
        $this->assertSame((int) $planA->id, (int) $item->subscription_plan_id);
        $this->assertSame(45.0, (float) $sub->fresh()->renewal_unit_price);

        $create = new \ReflectionMethod($billing, 'createRenewalOrder');
        $renewal = $create->invoke($billing, $sub->fresh());
        $line = $renewal->items()->firstOrFail();
        $this->assertSame(45.0, (float) $line->unit_price);
        $this->assertSame(45.0, (float) $line->total);
        $this->assertSame(4.5, (float) $line->tax_amount);
        $this->assertSame(49.5, (float) $renewal->grand_total);
        $this->assertSame((int) $planB->id, (int) $line->subscription_plan_id);
    }

    // ---- R29 --------------------------------------------------------------

    #[Test]
    public function two_lines_of_the_same_product_both_move_stock(): void
    {
        $this->seed();
        $product = $this->stockedProduct(10);
        $this->cartWithTwoLinesOf($product, 2);
        $before = (float) $product->fresh()->availableStock();

        $this->placeOfflineOrder()->assertSuccessful();

        $this->assertEqualsWithDelta($before - 4, (float) $product->fresh()->availableStock(), 0.001);
    }

    #[Test]
    public function stock_is_checked_for_the_total_of_all_lines_of_a_product(): void
    {
        $this->seed();
        $product = $this->stockedProduct(6);
        $this->cartWithTwoLinesOf($product, 4);
        $orders = Order::query()->count();

        $this->placeOfflineOrder()->assertStatus(422);

        $this->assertSame($orders, Order::query()->count());
        $this->assertEqualsWithDelta(6.0, (float) $product->fresh()->availableStock(), 0.001);
    }

    #[Test]
    public function a_line_movement_honours_a_movement_recorded_under_the_old_order_reference(): void
    {
        $this->seed();
        $product = $this->stockedProduct(10);
        $inventory = app(InventoryService::class);

        // Written before line references existed.
        $inventory->deduct($product, 3, InventoryMovement::ACTION_SALE, 'WENTO-LEGACY-1');
        $inventory->deduct($product, 3, InventoryMovement::ACTION_SALE, InventoryService::lineReference('WENTO-LEGACY-1', 77));
        $this->assertEqualsWithDelta(7.0, (float) $product->fresh()->stock_qty, 0.001);

        // New orders: one movement per line, retries stay idempotent.
        $inventory->deduct($product, 2, InventoryMovement::ACTION_SALE, InventoryService::lineReference('WENTO-NEW-1', 1));
        $inventory->deduct($product, 2, InventoryMovement::ACTION_SALE, InventoryService::lineReference('WENTO-NEW-1', 2));
        $inventory->deduct($product, 2, InventoryMovement::ACTION_SALE, InventoryService::lineReference('WENTO-NEW-1', 2));
        $this->assertEqualsWithDelta(3.0, (float) $product->fresh()->stock_qty, 0.001);
    }

    // ---- Low: webhook idempotency -----------------------------------------

    #[Test]
    public function a_failed_webhook_run_is_not_cached_for_the_genuine_event(): void
    {
        $this->seed();
        $body = (string) json_encode(['id' => 'evt_low_forged_1', 'type' => 'payment_intent.succeeded']);
        $calls = 0;

        // Forged delivery: the gateway rejects the signature.
        $forged = WebhookIdempotency::run('stripe', $body, [], function () use (&$calls) {
            $calls++;

            return ['ok' => false, 'message' => 'Invalid signature.'];
        });
        $this->assertSame(400, $forged['status']);
        $this->assertDatabaseMissing('inbound_webhook_events', ['event_id' => 'evt_low_forged_1']);

        // The genuine delivery with the same id is processed, then replayed.
        $genuine = WebhookIdempotency::run('stripe', $body, [], function () use (&$calls) {
            $calls++;

            return ['ok' => true];
        });
        $this->assertSame(200, $genuine['status']);
        $this->assertSame(2, $calls);
        $again = WebhookIdempotency::run('stripe', $body, [], fn () => ['ok' => true, 'unexpected' => true]);
        $this->assertTrue($again['response']['idempotent_replay'] ?? false);
        $this->assertArrayNotHasKey('unexpected', $again['response']);
    }

    #[Test]
    public function a_failure_cached_before_the_fix_does_not_block_the_event(): void
    {
        $this->seed();
        $body = (string) json_encode(['id' => 'evt_low_cached_400']);
        \App\Domain\Security\Models\InboundWebhookEvent::query()->forceCreate([
            'driver' => 'stripe', 'event_id' => 'evt_low_cached_400', 'payload_hash' => hash('sha256', $body),
            'status' => 'completed', 'http_status' => 400, 'response_payload' => json_encode(['ok' => false]),
        ]);

        $result = WebhookIdempotency::run('stripe', $body, [], fn () => ['ok' => true, 'ran' => true]);

        $this->assertSame(200, $result['status']);
        $this->assertTrue($result['response']['ran'] ?? false);
    }

    // ---- Low: raw exception messages --------------------------------------

    #[Test]
    public function shop_rest_cart_and_checkout_hide_internal_exception_messages(): void
    {
        $this->seed();
        $secret = 'SQLSTATE[HY000] [2002] Connection refused (db-internal.example:3306)';
        $product = Product::query()->where('sku', 'DEMO-001')->firstOrFail();
        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();

        $this->partialMock(\App\Domain\Checkout\Services\CartService::class, function ($mock) use ($secret) {
            $mock->shouldReceive('applyCoupon')->andThrow(new \RuntimeException($secret));
        });
        $res = $this->postJson('/api/v1/store/cart/coupon', ['code' => 'ANY']);
        $res->assertStatus(422);
        $this->assertStringNotContainsString('db-internal', $res->getContent());
        $this->assertSame('Could not update the cart.', $res->json('message'));

        // Validation messages written for shoppers still come through.
        $this->partialMock(\App\Domain\Checkout\Services\CartService::class, function ($mock) {
            $mock->shouldReceive('applyCoupon')->andThrow(\Illuminate\Validation\ValidationException::withMessages(['code' => 'This coupon has expired.']));
        });
        $this->postJson('/api/v1/store/cart/coupon', ['code' => 'ANY'])->assertStatus(422)->assertJsonPath('message', 'This coupon has expired.');

        $cart = \App\Domain\Checkout\Models\Cart::query()->latest('id')->firstOrFail();
        $method = PaymentMethod::query()->where('is_enabled', true)->where('driver', 'offline')->firstOrFail();
        $cart->forceFill(['meta' => ['compat_checkout' => [
            'billing' => ['firstname' => 'Ada', 'lastname' => 'B', 'street' => ['1 Main'], 'city' => 'Austin', 'country_id' => 'US', 'postcode' => '78701', 'email' => 'low@example.test'],
            'shippingMethod' => (string) ShippingMethod::query()->where('is_enabled', true)->value('id'),
            'paymentMethod' => (string) $method->id,
        ]]])->save();
        $this->partialMock(CheckoutService::class, function ($mock) use ($secret) {
            $mock->shouldReceive('place')->andThrow(new \RuntimeException($secret));
        });
        $res = $this->postJson('/api/v1/store/checkout-orders', []);
        $this->assertStringNotContainsString('db-internal', $res->getContent());
        $this->assertSame('Could not place the order.', $res->json('message'));
    }

    // ---- helpers ----------------------------------------------------------

    protected function paymentFirstMethod(): PaymentMethod
    {
        app(PaymentGatewayRegistry::class)->register(new class implements PaymentGateway, PreparesCheckoutPayment, VerifiesCheckoutPayment
        {
            public function driver(): string { return 'r7pf'; }
            public function checkoutLifecycle(): CheckoutLifecycle { return CheckoutLifecycle::PaymentFirst; }
            public function capture(Order $order, array $payload = []): PaymentCaptureResult { return PaymentCaptureResult::paid(); }
            public function supportsTransactionalCapture(): bool { return false; }
            public function prepareCheckoutPayment(CheckoutSnapshot $snapshot, PaymentCheckout $session): PaymentCheckoutResult
            {
                return PaymentCheckoutResult::requiresAction($session->token);
            }
            public function verifyCheckoutPayment(CheckoutSnapshot $snapshot, PaymentCheckout $session, array $paymentProof): PaymentVerificationResult
            {
                $ref = CheckoutRefundIntegrityTest::$fixedReference ?? 'pi_'.$session->token;

                return PaymentVerificationResult::paid($ref, $paymentProof, [], (float) $session->amount, (string) $session->currency_code);
            }
        });

        return PaymentMethod::query()->create(['code' => 'r7pf', 'name' => 'R7', 'driver' => 'r7pf', 'is_enabled' => true, 'position' => 99]);
    }

    protected function paidOrder(float $total): Order
    {
        return Order::createTrusted([
            'number' => 'R16-'.strtoupper(uniqid()),
            'email' => 'buyer@example.test',
            'status' => 'processing',
            'currency_code' => 'USD',
            'subtotal' => $total,
            'grand_total' => $total,
            'payment_status' => 'paid',
            'billing_address' => ['first_name' => 'B', 'line1' => '1 Main', 'city' => 'Town', 'country_code' => 'US'],
            'shipping_address' => ['first_name' => 'B', 'line1' => '1 Main', 'city' => 'Town', 'country_code' => 'US'],
        ]);
    }

    protected function issuedCard(Order $order, float $value): GiftCard
    {
        return GiftCard::query()->create([
            'product_id' => Product::query()->value('id'),
            'order_id' => $order->id,
            'code' => 'R16'.strtoupper(uniqid()),
            'initial_balance' => $value,
            'current_balance' => $value,
            'selected_amount' => $value,
            'status' => 'active',
            'issued_at' => now(),
        ]);
    }

    protected function stockedProduct(float $qty): Product
    {
        $product = Product::query()->where('sku', 'DEMO-001')->firstOrFail();
        $product->forceFill(['manage_stock' => true, 'allow_backorder' => false, 'reserved_qty' => 0])->save();
        $inventory = app(InventoryService::class);
        \App\Domain\Catalog\Models\WarehouseStock::query()->where('product_id', $product->id)->delete();
        $inventory->setLocationQty($product, $inventory->defaultWarehouse(), $qty);
        $inventory->rollupProductStock($product);

        $fresh = $product->fresh();
        $this->assertEqualsWithDelta($qty, (float) $fresh->stock_qty, 0.001);

        return $fresh;
    }

    protected function cartWithTwoLinesOf(Product $product, float $qty): void
    {
        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();
        $line = CartItem::query()->where('product_id', $product->id)->latest('id')->firstOrFail();
        $line->update(['qty' => $qty]);
        CartItem::query()->create($line->only(['cart_id', 'product_id', 'qty', 'unit_price']));
    }

    protected function placeOfflineOrder(): \Illuminate\Testing\TestResponse
    {
        $method = PaymentMethod::query()->where('is_enabled', true)->where('driver', 'offline')->whereNull('seller_id')->orderBy('position')->firstOrFail();
        $shipping = ShippingMethod::query()->where('is_enabled', true)->firstOrFail();

        return $this->postJson('/api/v1/checkout', [
            'email' => 'r29@example.test', 'payment_method_id' => $method->id, 'shipping_method_id' => $shipping->id,
            'billing_address' => $this->address(), 'shipping_address' => $this->address(),
        ]);
    }

    /** @return array<string, string> */
    protected function address(): array
    {
        return ['first_name' => 'Ada', 'last_name' => 'B', 'line1' => '1 Main', 'city' => 'Austin', 'state' => 'TX', 'postal_code' => '78701', 'country_code' => 'US'];
    }

    protected function startPaymentFirstCheckout(PaymentMethod $method, string $email = 'r7@example.test'): string
    {
        $product = Product::query()->where('sku', 'DEMO-001')->firstOrFail();
        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();
        $shipping = ShippingMethod::query()->where('is_enabled', true)->firstOrFail();

        return (string) $this->postJson('/api/v1/checkout', [
            'email' => $email, 'payment_method_id' => $method->id, 'shipping_method_id' => $shipping->id,
            'billing_address' => $this->address(), 'shipping_address' => $this->address(),
        ])->assertOk()->json('session_token');
    }
}

class FailingFulfilmentCheckoutService extends CheckoutService
{
    public function fulfillFromSnapshot(CheckoutSnapshot $snapshot, ?PaymentVerificationResult $verification = null, bool $deferGatewayCapture = false): array
    {
        throw new \RuntimeException('order write failed');
    }
}
