<?php

namespace Tests\Feature\R11;

use App\Domain\Catalog\Models\GiftCard;
use App\Domain\Catalog\Models\Product;
use App\Domain\Checkout\CheckoutSnapshot;
use App\Domain\Checkout\Models\Cart;
use App\Domain\Checkout\Models\CartItem;
use App\Domain\Checkout\Services\CartService;
use App\Domain\Checkout\Services\CheckoutService;
use App\Domain\Checkout\Services\CheckoutSnapshotBuilder;
use App\Domain\Customer\Models\Customer;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Payment\CheckoutLifecycle;
use App\Domain\Payment\Contracts\ChargesSavedMethods;
use App\Domain\Payment\Contracts\PaymentGateway;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Payment\Models\SavedPaymentMethod;
use App\Domain\Payment\PaymentCaptureResult;
use App\Domain\Payment\PaymentGatewayRegistry;
use App\Domain\Payment\PaymentVerificationResult;
use App\Domain\Payment\SavedChargeResult;
use App\Domain\Payment\SavedPaymentMethods;
use App\Domain\Settings\Models\EmailLog;
use App\Domain\Settings\ShopSetting;
use App\Domain\Shipping\Models\ShippingMethod;
use App\Domain\Subscription\Models\CustomerSubscription;
use App\Domain\Subscription\Models\SubscriptionPlan;
use App\Domain\Subscription\Services\SubscriptionBilling;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * 1.1.0 core payments: saved methods, authorize-only orders, held (pending) renewals,
 * a held renewal declined later, and dunning that settles an already-paid renewal.
 */
class CorePaymentsTest extends TestCase
{
    use RefreshDatabase;

    /** What the fake recurring gateway answers next, and how often it was charged. */
    public static ?SavedChargeResult $nextCharge = null;

    public static int $charges = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        self::$nextCharge = null;
        self::$charges = 0;
    }

    // ---- SavedPaymentMethods ------------------------------------------------------

    public function test_remember_makes_the_first_method_default_and_only_moves_default_when_asked(): void
    {
        $customer = Customer::factory()->create();

        $first = SavedPaymentMethods::remember($customer->id, 'stripe', 'pm_1', ['brand' => 'visa', 'last4' => '4242']);
        $this->assertTrue($first->is_default, 'the first method is the default');

        $second = SavedPaymentMethods::remember($customer->id, 'stripe', 'pm_2', ['brand' => 'mastercard', 'last4' => '5555']);
        $this->assertFalse($second->fresh()->is_default, 'a later method does not steal the default');
        $this->assertTrue($first->fresh()->is_default);

        $third = SavedPaymentMethods::remember($customer->id, 'paypal', 'tok_3', ['make_default' => true]);
        $this->assertTrue($third->fresh()->is_default);
        $this->assertFalse($first->fresh()->is_default);
        $this->assertSame(1, SavedPaymentMethod::query()->where('customer_id', $customer->id)->where('is_default', true)->count());
    }

    public function test_remember_updates_the_same_reference_and_clears_revoked_and_pending_action(): void
    {
        $customer = Customer::factory()->create();
        $method = SavedPaymentMethods::remember($customer->id, 'stripe', 'pm_same', [
            'brand' => 'visa', 'last4' => '4242', 'exp_month' => 1, 'exp_year' => 2030,
        ]);
        $method->forceFill(['revoked_at' => now(), 'pending_action_url' => 'https://hooks.stripe.com/3ds'])->save();

        $again = SavedPaymentMethods::remember($customer->id, 'stripe', 'pm_same', [
            'brand' => 'visa', 'last4' => 'card 1111', 'exp_month' => 2, 'exp_year' => 2031, 'gateway_customer_ref' => 'cus_A',
        ]);

        $this->assertSame($method->id, $again->id, 'same customer+driver+reference is updated, not duplicated');
        $this->assertSame(1, SavedPaymentMethod::query()->where('customer_id', $customer->id)->count());
        $fresh = $again->fresh();
        $this->assertNull($fresh->revoked_at);
        $this->assertNull($fresh->pending_action_url);
        $this->assertSame('1111', $fresh->last4, 'last4 keeps digits only');
        $this->assertSame(2031, (int) $fresh->exp_year);
        $this->assertSame('cus_A', $fresh->gateway_customer_ref);
    }

    public function test_gateway_customer_ref_reuses_the_newest_ref_per_driver(): void
    {
        $customer = Customer::factory()->create();
        $other = Customer::factory()->create();

        $this->assertNull(SavedPaymentMethods::gatewayCustomerRef($customer->id, 'stripe'));

        SavedPaymentMethods::remember($customer->id, 'stripe', 'pm_a', ['gateway_customer_ref' => 'cus_old']);
        SavedPaymentMethods::remember($customer->id, 'stripe', 'pm_b', ['gateway_customer_ref' => 'cus_new']);
        SavedPaymentMethods::remember($customer->id, 'stripe', 'pm_c'); // no ref: ignored
        SavedPaymentMethods::remember($other->id, 'stripe', 'pm_x', ['gateway_customer_ref' => 'cus_other']);

        $this->assertSame('cus_new', SavedPaymentMethods::gatewayCustomerRef($customer->id, 'stripe'));
        $this->assertNull(SavedPaymentMethods::gatewayCustomerRef($customer->id, 'paypal'));
        $this->assertSame('cus_other', SavedPaymentMethods::gatewayCustomerRef($other->id, 'stripe'));
    }

    public function test_must_save_only_for_a_signed_in_customer_with_a_subscription_line(): void
    {
        $customer = Customer::factory()->create();
        $plan = $this->plan();
        $product = $this->product();

        $subCart = $this->cartWith($product, $plan->id, $customer);
        $plainCart = $this->cartWith($product, null, $customer);

        $this->assertTrue(SavedPaymentMethods::mustSave($this->snapshot($subCart, $customer)));
        $this->assertFalse(SavedPaymentMethods::mustSave($this->snapshot($subCart, null)), 'guests never get a saved method');
        $this->assertFalse(SavedPaymentMethods::mustSave($this->snapshot($plainCart, $customer)), 'no subscription line, nothing to save');
        $this->assertSame($customer->id, SavedPaymentMethods::customerIdFor($this->snapshot($plainCart, $customer)));
        $this->assertNull(SavedPaymentMethods::customerIdFor($this->snapshot($plainCart, null)));
    }

    // ---- Authorize-only checkout -------------------------------------------------

    public function test_authorized_payment_creates_an_unpaid_authorized_order_and_paid_effects_wait_for_capture(): void
    {
        Mail::fake();
        $this->actingAs(Admin::query()->firstOrFail(), 'admin');
        $giftCard = $this->giftCardProduct();
        $plan = $this->plan();
        $subProduct = $this->subscribedProduct($plan);

        $customer = Customer::factory()->create(['email' => 'auth-buyer@example.com']);
        $cart = Cart::query()->create(['session_id' => 'auth-'.uniqid(), 'customer_id' => $customer->id]);
        $this->actingAs($customer, 'customer');
        $carts = app(CartService::class);
        $carts->add($cart, $giftCard, 1, [], [], null, [
            'fixed_amount_id' => $giftCard->giftCardAmounts()->firstOrFail()->id,
            'recipient_name' => 'Alex',
            'recipient_email' => 'alex@example.com',
            'sender_name' => 'Sam',
        ]);
        $carts->add($cart, $subProduct, 1, [], [], $plan->id);
        $this->assertSame(1, $cart->items()->whereNotNull('subscription_plan_id')->count());

        $payment = PaymentMethod::query()->where('is_enabled', true)->orderBy('id')->firstOrFail();
        $shipping = ShippingMethod::query()->where('is_enabled', true)->orderBy('id')->first();
        $address = ['first_name' => 'Auth', 'last_name' => 'Buyer', 'line1' => '1 Main St', 'city' => 'Austin', 'postal_code' => '78701', 'country_code' => 'US'];

        $result = DB::transaction(function () use ($cart, $customer, $payment, $shipping, $address) {
            $snapshot = app(CheckoutSnapshotBuilder::class)->build($cart, [
                'email' => $customer->email,
                'payment_method_id' => $payment->id,
                'shipping_method_id' => $shipping?->id,
                'billing_address' => $address,
                'shipping_address' => $address,
            ], $customer);

            return app(CheckoutService::class)->fulfillFromSnapshot(
                $snapshot,
                PaymentVerificationResult::authorized('pi_auth_1', [], ['authorization_status' => 'requires_capture'], $snapshot->grandTotal, 'USD'),
            );
        });

        // The gift card (virtual) and the subscription line may land in separate orders of one checkout.
        $orders = collect($result['orders'] ?? [$result['order']])->map(fn (Order $o) => $o->fresh());
        $this->assertNotEmpty($orders);
        foreach ($orders as $placed) {
            $this->assertSame('authorized', $placed->payment_status);
            $this->assertEquals(0, (float) $placed->amount_paid, 'nothing is paid while the money is only held');
            $this->assertGreaterThan(0, (float) $placed->grand_total);
            $this->assertTrue($placed->statusHistories()->where('comment', 'like', '%payment authorized%')->exists());
        }
        $order = $orders->first(fn (Order $o) => $o->items()->whereNotNull('subscription_plan_id')->exists());
        $this->assertNotNull($order);

        $this->assertSame(0, GiftCard::query()->count(), 'no gift card before capture');
        $sub = CustomerSubscription::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame(CustomerSubscription::STATUS_PENDING, $sub->status, 'subscription waits for capture');
        $this->assertNull($sub->next_renewal_at);
        $this->assertFalse($this->mailLogged('order_paid_customer'), 'no paid email before capture');

        // Merchant captures: the gateway marks the order(s) paid.
        foreach ($orders as $placed) {
            $placed->updateTrusted(['payment_status' => 'paid', 'amount_paid' => $placed->grand_total, 'amount_due' => 0]);
        }

        $this->assertSame(1, GiftCard::query()->count(), 'gift card issued on capture');
        $this->assertSame(CustomerSubscription::STATUS_ACTIVE, $sub->fresh()->status);
        $this->assertNotNull($sub->fresh()->next_renewal_at);
        $this->assertTrue($this->mailLogged('order_paid_customer'), 'paid email goes out on capture');
    }

    // ---- Held (pending) renewals --------------------------------------------------

    public function test_pending_renewal_keeps_the_subscription_active_advances_the_period_and_sends_no_failure_email(): void
    {
        $sub = $this->subscribe();
        $this->chargeable($sub);
        $due = now()->subMinute()->startOfMinute();
        $sub->forceFill(['next_renewal_at' => $due])->save();
        self::$nextCharge = SavedChargeResult::pending('Held for review by the provider.');

        app(SubscriptionBilling::class)->tick(10);

        $fresh = $sub->fresh();
        $this->assertSame(1, self::$charges);
        $this->assertSame(CustomerSubscription::STATUS_ACTIVE, $fresh->status);
        $this->assertSame(1, (int) $fresh->cycles_completed);
        $this->assertTrue($fresh->next_renewal_at->greaterThan($due->copy()->addDays(27)), 'period moves on');
        $this->assertSame(0, (int) $fresh->dunning_attempts);
        $this->assertNull($fresh->last_renewal_error);

        $renewal = Order::query()->findOrFail($fresh->last_renewal_order_id);
        $this->assertNotSame('paid', $renewal->payment_status);
        $this->assertSame('pending', $renewal->payment_details['subscription_charge'] ?? null);
        $this->assertTrue($renewal->statusHistories()->where('comment', 'Held for review by the provider.')->exists());
        $this->assertFalse($this->mailLogged('subscription_renewal'), 'no "renewal failed" email for a held charge');
    }

    public function test_held_renewal_declined_later_puts_the_period_back_into_dunning(): void
    {
        $sub = $this->subscribe();
        $this->chargeable($sub);
        $due = now()->subMinute()->startOfMinute();
        $sub->forceFill(['next_renewal_at' => $due])->save();
        self::$nextCharge = SavedChargeResult::pending('Held for review.');
        app(SubscriptionBilling::class)->tick(10);

        $renewal = Order::query()->findOrFail($sub->fresh()->last_renewal_order_id);
        $this->assertSame(1, (int) $sub->fresh()->cycles_completed);

        // Provider webhook: declined after review.
        $renewal->updateTrusted(['payment_status' => 'failed']);

        $fresh = $sub->fresh();
        $this->assertSame(CustomerSubscription::STATUS_PAST_DUE, $fresh->status);
        $this->assertSame(0, (int) $fresh->cycles_completed, 'the held period is no longer counted');
        $this->assertSame($due->toIso8601String(), $fresh->next_renewal_at->toIso8601String(), 'back on the original due date');
        $this->assertSame(1, (int) $fresh->dunning_attempts);
        $this->assertNotNull($fresh->last_renewal_error);
        $this->assertSame('failed', $renewal->fresh()->payment_details['subscription_charge'] ?? null);
        $this->assertTrue($this->mailLogged('subscription_renewal'), 'now the customer is told');

        // A second failed write must not count the period twice.
        $renewal->fresh()->updateTrusted(['payment_status' => 'pending']);
        $renewal->fresh()->updateTrusted(['payment_status' => 'failed']);
        $this->assertSame(0, (int) $sub->fresh()->cycles_completed);
        $this->assertSame(1, (int) $sub->fresh()->dunning_attempts);
    }

    public function test_failed_status_on_an_ordinary_order_does_not_touch_subscriptions(): void
    {
        $sub = $this->subscribe();
        $other = $this->subscribe();
        $plainRenewal = Order::query()->findOrFail($other->order_id);
        $sub->forceFill(['last_renewal_order_id' => $plainRenewal->id])->save();

        app(SubscriptionBilling::class)->renewalPaymentFailed($plainRenewal);

        $this->assertSame(CustomerSubscription::STATUS_ACTIVE, $sub->fresh()->status);
    }

    // ---- Dunning: retryPastDue -----------------------------------------------------

    public function test_retry_past_due_settles_an_already_paid_renewal_without_charging(): void
    {
        $sub = $this->subscribe();
        $this->chargeable($sub);
        $renewal = $this->renewalOrder($sub, 'paid');
        $due = now()->subDays(5)->startOfMinute();
        $sub->forceFill([
            'status' => CustomerSubscription::STATUS_PAST_DUE,
            'next_renewal_at' => $due,
            'last_renewal_order_id' => $renewal->id,
            'dunning_attempts' => 1,
            'renewal_attempts' => 1,
            'last_dunning_at' => now()->subDays(4),
            'last_renewal_error' => 'card declined',
        ])->save();

        $ordersBefore = Order::query()->count();
        app(SubscriptionBilling::class)->tick(10);

        $fresh = $sub->fresh();
        $this->assertSame(0, self::$charges, 'a paid renewal is never charged again');
        $this->assertSame($ordersBefore, Order::query()->count(), 'no new renewal order either');
        $this->assertSame($renewal->id, (int) $fresh->last_renewal_order_id);
        $this->assertSame(CustomerSubscription::STATUS_ACTIVE, $fresh->status);
        $this->assertSame(1, (int) $fresh->cycles_completed);
        $this->assertSame(0, (int) $fresh->dunning_attempts);
        $this->assertNull($fresh->last_renewal_error);
        $this->assertTrue($fresh->next_renewal_at->greaterThan($due->copy()->addDays(27)));
        // The payment is marked as used for its own period, so no gateway can count it for the next one.
        $this->assertTrue((bool) data_get($renewal->fresh()->payment_details, 'subscription_period_settled'));
        // Settling again (an overlapping billing run) changes nothing.
        $sub->forceFill(['status' => CustomerSubscription::STATUS_PAST_DUE])->save();
        $this->assertFalse(app(SubscriptionBilling::class)->settlePaidRenewal($sub->fresh()));
        $this->assertSame(1, (int) $sub->fresh()->cycles_completed);
    }

    public function test_retry_past_due_charges_when_the_last_renewal_is_unpaid(): void
    {
        $sub = $this->subscribe();
        $this->chargeable($sub);
        $renewal = $this->renewalOrder($sub, 'pending');
        $sub->forceFill([
            'status' => CustomerSubscription::STATUS_PAST_DUE,
            'next_renewal_at' => now()->subDays(5),
            'last_renewal_order_id' => $renewal->id,
            'dunning_attempts' => 1,
            'renewal_attempts' => 1,
            'last_dunning_at' => now()->subDays(4),
        ])->save();
        self::$nextCharge = SavedChargeResult::paid();

        app(SubscriptionBilling::class)->tick(10);

        $fresh = $sub->fresh();
        $this->assertSame(1, self::$charges, 'an unpaid renewal is retried');
        $this->assertSame(CustomerSubscription::STATUS_ACTIVE, $fresh->status);
        $this->assertSame(1, (int) $fresh->cycles_completed);
        $this->assertSame('paid', Order::query()->findOrFail($fresh->last_renewal_order_id)->payment_status);
    }

    // ---- helpers -----------------------------------------------------------------

    private function mailLogged(string $template): bool
    {
        return EmailLog::query()->where('template_code', $template)->exists();
    }

    private function plan(): SubscriptionPlan
    {
        return SubscriptionPlan::query()->create([
            'code' => 'PLAN-'.uniqid(),
            'name' => 'R11 Monthly',
            'billing_cycle' => 'monthly',
            'interval_count' => 1,
            'cycle' => 1,
            'frequency' => 'month',
            'price' => 20,
            'is_enabled' => true,
        ]);
    }

    private function product(): Product
    {
        return Product::query()->create([
            'type' => 'simple',
            'sku' => 'R11-SUB-'.uniqid(),
            'price' => 20,
            'manage_stock' => false,
            'is_enabled' => true,
        ]);
    }

    private function subscribedProduct(SubscriptionPlan $plan): Product
    {
        $sku = 'R11-SUBP-'.uniqid();
        $this->post('/admin/products', $this->withProductCategories([
            'type' => 'simple',
            'name' => 'R11 Subscribed',
            'sku' => $sku,
            'price' => 20,
            'is_enabled' => true,
            'manage_stock' => false,
            'subscription_enabled' => true,
            'purchase_option' => 'subscription',
            'subscription_plans' => [
                ['subscription_plan_id' => $plan->id, 'price' => 20, 'is_enabled' => true, 'is_default' => true],
            ],
        ]))->assertProductSaveRedirect($sku);

        return Product::query()->where('sku', $sku)->firstOrFail();
    }

    private function giftCardProduct(): Product
    {
        $this->post('/admin/products', $this->withProductCategories([
            'type' => 'gift_card',
            'name' => 'R11 Gift Card',
            'slug' => 'r11-gift-card',
            'sku' => 'R11-GC',
            'price' => 50,
            'is_enabled' => true,
            'gift_card' => [
                'amount_type' => 'fixed',
                'delivery_method' => 'email',
                'validity_type' => 'days',
                'validity_days' => 365,
                'allow_online_redemption' => true,
                'allow_partial_redemption' => true,
                'usage_type' => 'multiple',
                'recipient_name_enabled' => true,
                'recipient_email_enabled' => true,
                'sender_name_enabled' => true,
            ],
            'gift_card_amounts' => [
                ['value' => 50, 'selling_price' => 50, 'is_enabled' => true, 'position' => 0],
            ],
        ]))->assertProductSaveRedirect('R11-GC');

        return Product::query()->where('sku', 'R11-GC')->firstOrFail();
    }

    private function cartWith(Product $product, ?int $planId, ?Customer $customer): Cart
    {
        $cart = Cart::query()->create(['session_id' => 'r11-'.uniqid(), 'customer_id' => $customer?->id]);
        $item = new CartItem;
        $item->forceFill([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'subscription_plan_id' => $planId,
            'qty' => 1,
            'unit_price' => 20,
        ])->save();

        return $cart;
    }

    private function snapshot(Cart $cart, ?Customer $customer): CheckoutSnapshot
    {
        return new CheckoutSnapshot(
            cart: $cart,
            payload: [],
            totals: [],
            paymentMethod: PaymentMethod::query()->firstOrFail(),
            shippingMethod: null,
            customer: $customer,
            grandTotal: 20,
            captureAmount: 20,
            amountDue: null,
            hasDueNow: false,
        );
    }

    private function subscribe(): CustomerSubscription
    {
        $customer = Customer::factory()->create();
        $plan = $this->plan();
        $product = $this->product();
        $order = Order::createTrusted([
            'number' => 'R11-SUB-'.uniqid(),
            'customer_id' => $customer->id,
            'email' => $customer->email,
            'status' => 'processing',
            'currency_code' => 'USD',
            'subtotal' => 20,
            'grand_total' => 20,
            'payment_status' => 'paid',
            'amount_paid' => 20,
            'amount_due' => 0,
            'billing_address' => ['first_name' => 'A', 'line1' => 'x', 'city' => 'y', 'country_code' => 'US'],
            'shipping_address' => ['first_name' => 'A', 'line1' => 'x', 'city' => 'y', 'country_code' => 'US'],
        ]);
        $item = OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'subscription_plan_id' => $plan->id,
            'sku' => $product->sku,
            'name' => 'Subscription',
            'qty' => 1,
            'unit_price' => 20,
            'total' => 20,
        ]);
        app(SubscriptionBilling::class)->startFromOrder($order->refresh());

        return CustomerSubscription::query()->where('order_item_id', $item->id)->firstOrFail();
    }

    private function renewalOrder(CustomerSubscription $sub, string $paymentStatus): Order
    {
        return Order::createTrusted([
            'number' => 'R11-REN-'.uniqid(),
            'customer_id' => $sub->customer_id,
            'email' => $sub->customer->email,
            'status' => 'pending',
            'currency_code' => 'USD',
            'subtotal' => 20,
            'grand_total' => 20,
            'payment_status' => $paymentStatus,
            'amount_paid' => $paymentStatus === 'paid' ? 20 : 0,
            'amount_due' => $paymentStatus === 'paid' ? 0 : 20,
            'customer_note' => 'Subscription renewal',
            'payment_details' => ['subscription_renewal' => true],
            'billing_address' => ['first_name' => 'A', 'line1' => 'x', 'city' => 'y', 'country_code' => 'US'],
            'shipping_address' => ['first_name' => 'A', 'line1' => 'x', 'city' => 'y', 'country_code' => 'US'],
        ]);
    }

    /** Saved card + a recurring gateway whose answer the test controls. */
    private function chargeable(CustomerSubscription $sub): void
    {
        ShopSetting::put('payments.charge_saved_methods', true);
        $method = PaymentMethod::query()->create([
            'code' => 'R11-REC-'.uniqid(),
            'name' => 'R11 Recurring',
            'driver' => 'r11-recurring',
            'is_enabled' => true,
        ]);
        $sub->order?->updateTrusted(['payment_method_id' => $method->id]);

        app(PaymentGatewayRegistry::class)->register(new class implements ChargesSavedMethods, PaymentGateway
        {
            public function driver(): string
            {
                return 'r11-recurring';
            }

            public function checkoutLifecycle(): CheckoutLifecycle
            {
                return CheckoutLifecycle::OrderFirst;
            }

            public function capture(Order $order, array $payload = []): PaymentCaptureResult
            {
                return PaymentCaptureResult::pending();
            }

            public function supportsTransactionalCapture(): bool
            {
                return false;
            }

            public function storedReferenceIsUsable(?string $reference): bool
            {
                return $reference !== null && $reference !== '';
            }

            public function chargeStored(Order $order, string $reference, array $payload = []): SavedChargeResult
            {
                CorePaymentsTest::$charges++;

                return CorePaymentsTest::$nextCharge ?? SavedChargeResult::paid();
            }
        });

        SavedPaymentMethod::query()->create([
            'customer_id' => $sub->customer_id,
            'driver' => 'r11-recurring',
            'reference' => 'pm_r11_ok',
            'brand' => 'visa',
            'last4' => '4242',
            'is_default' => true,
        ]);
    }
}
