<?php

namespace Tests\Feature\R11;

use App\Domain\Auth\Models\Permission;
use App\Domain\Auth\Models\Role;
use App\Domain\Catalog\Models\Product;
use App\Domain\Customer\Models\Customer;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Services\PaymentRefundService;
use App\Domain\Payment\CheckoutLifecycle;
use App\Domain\Payment\Contracts\ChargesSavedMethods;
use App\Domain\Payment\Contracts\PaymentGateway;
use App\Domain\Payment\Contracts\RefundsPayments;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Payment\Models\SavedPaymentMethod;
use App\Domain\Payment\PaymentCaptureResult;
use App\Domain\Payment\PaymentGatewayRegistry;
use App\Domain\Payment\SavedChargeResult;
use App\Domain\Settings\ShopSetting;
use App\Domain\Subscription\Models\CustomerSubscription;
use App\Domain\Subscription\Models\SubscriptionPlan;
use App\Domain\Subscription\Services\SubscriptionBilling;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * 1.1.0 admin/customer payment screens: saved payment methods, capture/void of held
 * payments, amount refunds and the paid_total refund base.
 */
class AdminPaymentScreensTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    public static array $calls = [];

    /** @var mixed what the fake gateway's capture/void returns */
    public static mixed $authAnswer = null;

    public static ?PaymentCaptureResult $refundAnswer = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        self::$calls = [];
        self::$authAnswer = null;
        self::$refundAnswer = null;
        $this->registerFakeGateway();
    }

    // ---- Customer: Account → Payment methods ----------------------------------

    public function test_customer_lists_and_changes_only_their_own_methods(): void
    {
        $me = Customer::factory()->create();
        $other = Customer::factory()->create();
        $a = $this->saved($me, 'pm_a', true);
        $b = $this->saved($me, 'pm_b', false);
        $theirs = $this->saved($other, 'pm_x', true);
        $this->saved($me, 'pm_gone', false)->forceFill(['revoked_at' => now()])->save();

        $this->actingAs($me, 'customer');
        $list = $this->getJson('/api/v1/account/payment-methods')->assertOk()->json('payment_methods');
        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_column($list, 'id'), 'own, unrevoked methods only');

        $this->postJson('/api/v1/account/payment-methods/'.$b->id.'/default')->assertOk()->assertJsonPath('ok', true);
        $this->assertTrue($b->fresh()->is_default);
        $this->assertFalse($a->fresh()->is_default);

        $this->postJson('/api/v1/account/payment-methods/'.$theirs->id.'/default')->assertNotFound();
        $this->deleteJson('/api/v1/account/payment-methods/'.$theirs->id)->assertNotFound();
        $this->assertNull($theirs->fresh()->revoked_at);
        $this->assertTrue($theirs->fresh()->is_default, 'another customer\'s default is untouched');
    }

    public function test_guest_cannot_use_the_payment_methods_api(): void
    {
        $this->getJson('/api/v1/account/payment-methods')->assertUnauthorized();
    }

    public function test_expired_method_cannot_become_default(): void
    {
        $me = Customer::factory()->create();
        $this->saved($me, 'pm_ok', true);
        $old = $this->saved($me, 'pm_old', false);
        $old->forceFill(['exp_month' => 1, 'exp_year' => 2001])->save();

        $this->actingAs($me, 'customer')
            ->postJson('/api/v1/account/payment-methods/'.$old->id.'/default')
            ->assertStatus(422);
        $this->assertFalse($old->fresh()->is_default);
    }

    public function test_removing_the_only_method_of_an_active_subscription_needs_confirmation_and_default_moves(): void
    {
        $me = Customer::factory()->create();
        $sub = $this->activeSubscription($me);
        $only = $this->saved($me, 'pm_only', true);
        $paypalLike = $this->saved($me, 'tok_other_driver', false, 'other-driver');

        $this->actingAs($me, 'customer');
        $this->deleteJson('/api/v1/account/payment-methods/'.$only->id)
            ->assertStatus(409)
            ->assertJsonPath('needs_confirmation', true)
            ->assertJsonPath('subscriptions', 1);
        $this->assertNull($only->fresh()->revoked_at, 'nothing removed without confirmation');

        $this->deleteJson('/api/v1/account/payment-methods/'.$only->id.'?confirm=1')->assertOk()->assertJsonPath('ok', true);
        $this->assertNotNull($only->fresh()->revoked_at);
        $this->assertFalse((bool) $only->fresh()->is_default);
        $this->assertTrue($paypalLike->fresh()->is_default, 'the next usable method becomes the default');
        $this->assertSame(CustomerSubscription::STATUS_ACTIVE, $sub->fresh()->status);
    }

    public function test_second_method_of_the_same_gateway_can_be_removed_without_confirmation(): void
    {
        $me = Customer::factory()->create();
        $this->activeSubscription($me);
        $keep = $this->saved($me, 'pm_keep', true);
        $spare = $this->saved($me, 'pm_spare', false);

        $this->actingAs($me, 'customer')
            ->deleteJson('/api/v1/account/payment-methods/'.$keep->id)
            ->assertOk();
        $this->assertNotNull($keep->fresh()->revoked_at);
        $this->assertTrue($spare->fresh()->is_default);
    }

    // ---- Admin: remove a customer's saved method ---------------------------------

    public function test_admin_payment_method_removal_needs_the_customers_permission(): void
    {
        $customer = Customer::factory()->create();
        $method = $this->saved($customer, 'pm_staff', true);
        $url = '/admin/customers/'.$customer->id.'/payment-methods/'.$method->id;

        $this->actingAs($this->staff(['orders.manage'], 'noperm'), 'admin')
            ->from('/admin/customers/'.$customer->id)
            ->delete($url)
            ->assertForbidden();
        $this->assertNull($method->fresh()->revoked_at);

        $this->actingAs($this->staff(['customers.customers'], 'withperm'), 'admin')
            ->from('/admin/customers/'.$customer->id)
            ->delete($url)
            ->assertRedirect('/admin/customers/'.$customer->id)
            ->assertSessionHas('success');
        $this->assertNotNull($method->fresh()->revoked_at);
    }

    public function test_admin_cannot_remove_a_method_through_another_customer(): void
    {
        $owner = Customer::factory()->create();
        $other = Customer::factory()->create();
        $method = $this->saved($owner, 'pm_owner', true);

        $this->actingAs(Admin::query()->firstOrFail(), 'admin')
            ->delete('/admin/customers/'.$other->id.'/payment-methods/'.$method->id)
            ->assertNotFound();
        $this->assertNull($method->fresh()->revoked_at);
    }

    // ---- Admin: capture / void ---------------------------------------------------

    public function test_capture_is_refused_unless_the_payment_is_an_open_authorization(): void
    {
        $this->asSuperAdmin();
        $paid = $this->order(['payment_status' => 'paid'], ['authorization_status' => 'requires_capture']);
        $this->from('/admin/orders/'.$paid->id.'/edit')
            ->post('/admin/orders/'.$paid->id.'/payment/capture')
            ->assertSessionHas('error', 'This payment is not an open authorization.');

        $noAuth = $this->order(['payment_status' => 'pending'], []);
        $this->post('/admin/orders/'.$noAuth->id.'/payment/void')
            ->assertSessionHas('error', 'This payment is not an open authorization.');

        $this->assertSame([], self::$calls, 'the gateway is never called');
    }

    public function test_capture_calls_the_gateway_records_a_note_and_closes_the_authorization(): void
    {
        $admin = $this->asSuperAdmin();
        $order = $this->order(['payment_status' => 'authorized'], ['authorization_status' => 'requires_capture']);

        $this->from('/admin/orders/'.$order->id.'/edit')
            ->post('/admin/orders/'.$order->id.'/payment/capture')
            ->assertRedirect('/admin/orders/'.$order->id.'/edit')
            ->assertSessionHas('success', 'Payment captured.');

        $this->assertSame(['capture:'.$order->id], self::$calls);
        $gw = $order->fresh()->payment_details['gateway'];
        $this->assertSame('captured', $gw['authorization_status']);
        $this->assertTrue($gw['captured']);
        $this->assertTrue($order->statusHistories()->where('comment', 'Payment captured by admin ('.$admin->email.').')->exists());

        // Closed now: a second capture is refused without calling the gateway.
        $this->post('/admin/orders/'.$order->id.'/payment/capture')->assertSessionHas('error');
        $this->assertCount(1, self::$calls);
    }

    public function test_void_failure_from_the_gateway_is_reported_and_noted(): void
    {
        $this->asSuperAdmin();
        $order = $this->order(['payment_status' => 'authorized'], ['authorization_status' => 'authorized']);
        self::$authAnswer = ['ok' => false, 'message' => 'Authorization already expired'];

        $this->post('/admin/orders/'.$order->id.'/payment/void')
            ->assertSessionHas('error', 'Authorization already expired');

        $this->assertSame(['void:'.$order->id], self::$calls);
        $this->assertSame('authorized', $order->fresh()->payment_details['gateway']['authorization_status']);
        $this->assertTrue($order->statusHistories()->where('comment', 'like', 'Payment authorization voided by admin failed: Authorization already expired')->exists());
    }

    public function test_void_succeeds_and_marks_voided(): void
    {
        $this->asSuperAdmin();
        $order = $this->order(['payment_status' => 'authorized'], ['authorization_status' => 'authorized']);

        $this->post('/admin/orders/'.$order->id.'/payment/void')->assertSessionHas('success', 'Authorization voided.');

        $this->assertSame('voided', $order->fresh()->payment_details['gateway']['authorization_status']);
    }

    public function test_capture_is_refused_while_another_capture_holds_the_lock(): void
    {
        $this->asSuperAdmin();
        $order = $this->order(['payment_status' => 'authorized'], ['authorization_status' => 'requires_capture']);
        $lock = Cache::lock('order-authorization:'.$order->id, 60);
        $this->assertTrue($lock->get());

        try {
            $this->post('/admin/orders/'.$order->id.'/payment/capture')
                ->assertSessionHas('error', 'Another capture or void is already running for this order.');
        } finally {
            $lock->release();
        }
        $this->assertSame([], self::$calls);
    }

    public function test_capture_and_void_need_the_orders_permission(): void
    {
        $order = $this->order(['payment_status' => 'authorized'], ['authorization_status' => 'requires_capture']);
        $this->actingAs($this->staff(['customers.customers'], 'nocap'), 'admin')
            ->post('/admin/orders/'.$order->id.'/payment/capture')
            ->assertForbidden();
        $this->assertSame([], self::$calls);
    }

    // ---- Admin: refund an amount -------------------------------------------------

    public function test_amount_refunds_partial_twice_then_full_moves_the_order_to_refunded(): void
    {
        $this->asSuperAdmin();
        $order = $this->order(['payment_status' => 'paid', 'grand_total' => 100, 'subtotal' => 100, 'amount_paid' => 100]);
        $url = '/admin/orders/'.$order->id.'/refund-amount';

        $this->post($url, ['amount' => 30, 'reason' => 'late'])->assertSessionHas('success');
        $this->post($url, ['amount' => 30])->assertSessionHas('success');
        $fresh = $order->fresh();
        $this->assertEquals(60, (float) $fresh->refunded_total);
        $this->assertSame('partially_refunded', $fresh->payment_status);
        $this->assertCount(2, $fresh->payment_details['refunds']);
        $this->assertEquals(100, (float) $fresh->payment_details['paid_total']);
        $this->assertSame('late', $fresh->payment_details['refunds'][0]['reason']);

        // Asking for more than is left refunds only what is left.
        $this->post($url, ['amount' => 50])
            ->assertSessionHas('success', 'Refunded 40.00 (the most left to refund on this order).');
        $fresh = $order->fresh();
        $this->assertEquals(100, (float) $fresh->refunded_total);
        $this->assertSame('refunded', $fresh->payment_status);
        $this->assertSame('refunded', $fresh->status, 'a full refund moves the order to the refunded stage');
        $this->assertSame(['refund:30', 'refund:30', 'refund:40'], self::$calls);

        // Nothing left: refused, gateway not called.
        $this->post($url, ['amount' => 1])->assertSessionHas('error', 'Only paid orders can be refunded.');
        $this->assertCount(3, self::$calls);
    }

    public function test_amount_refund_is_refused_for_unpaid_orders_and_when_the_gateway_declines(): void
    {
        $this->asSuperAdmin();
        $pending = $this->order(['payment_status' => 'pending']);
        $this->post('/admin/orders/'.$pending->id.'/refund-amount', ['amount' => 5])
            ->assertSessionHas('error', 'Only paid orders can be refunded.');

        $paid = $this->order(['payment_status' => 'paid', 'grand_total' => 50, 'subtotal' => 50]);
        self::$refundAnswer = PaymentCaptureResult::failed('Charge is disputed');
        $this->post('/admin/orders/'.$paid->id.'/refund-amount', ['amount' => 5])
            ->assertSessionHas('error', 'Charge is disputed');
        $this->assertEquals(0, (float) $paid->fresh()->refunded_total);
        $this->assertSame('paid', $paid->fresh()->payment_status);

        $this->post('/admin/orders/'.$paid->id.'/refund-amount', ['amount' => 0])->assertSessionHasErrors('amount');
    }

    public function test_product_refund_then_amount_refund_never_exceeds_what_was_paid(): void
    {
        $this->asSuperAdmin();
        $order = $this->order(['payment_status' => 'paid', 'grand_total' => 100, 'subtotal' => 100, 'amount_paid' => 100]);
        [$first] = $this->items($order, [40, 60]);

        // Refund one product (40): grand_total drops to 60, paid_total stays 100.
        $this->post('/admin/orders/'.$order->id.'/refund', [
            'items' => [['order_item_id' => $first->id, 'qty' => 1]],
        ])->assertSessionHas('success');
        $fresh = $order->fresh();
        $this->assertEquals(60, (float) $fresh->grand_total);
        $this->assertEquals(40, (float) $fresh->refunded_total);
        $this->assertEquals(100, (float) $fresh->payment_details['paid_total']);

        // The rest by amount: 60 is left of the 100 paid, not 60 - 40.
        app(PaymentRefundService::class)->refundAmount($fresh, 500, 'rest');
        $fresh = $order->fresh();
        $this->assertEquals(100, (float) $fresh->refunded_total, 'refunds stop at what was paid');
        $this->assertSame('refunded', $fresh->payment_status);
        $this->assertSame(['refund:40', 'refund:60'], self::$calls);
    }

    public function test_amount_refund_then_product_refund_is_capped_by_the_remaining_paid_total(): void
    {
        $this->asSuperAdmin();
        $order = $this->order(['payment_status' => 'paid', 'grand_total' => 100, 'subtotal' => 100, 'amount_paid' => 100]);
        [$first] = $this->items($order, [40, 60]);

        $this->post('/admin/orders/'.$order->id.'/refund-amount', ['amount' => 80])->assertSessionHas('success');
        $this->post('/admin/orders/'.$order->id.'/refund', [
            'items' => [['order_item_id' => $first->id, 'qty' => 1]],
        ])->assertSessionHas('error', 'Refund amount exceeds the remaining paid total.');

        $this->assertEquals(80, (float) $order->fresh()->refunded_total);
        $this->assertSame(['refund:80'], self::$calls);
    }

    public function test_refund_service_ignores_requests_on_a_fully_refunded_order(): void
    {
        $order = $this->order(['payment_status' => 'paid', 'grand_total' => 20, 'subtotal' => 20]);
        app(PaymentRefundService::class)->refundAmount($order, 20);
        app(PaymentRefundService::class)->refundAmount($order->fresh(), 20);

        $this->assertEquals(20, (float) $order->fresh()->refunded_total);
        $this->assertSame(['refund:20'], self::$calls);
    }

    public function test_refund_service_surfaces_gateway_failure_as_validation_error(): void
    {
        $order = $this->order(['payment_status' => 'paid', 'grand_total' => 20, 'subtotal' => 20]);
        self::$refundAnswer = PaymentCaptureResult::failed('nope');

        try {
            app(PaymentRefundService::class)->refundAmount($order, 5);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertSame('nope', collect($e->errors())->flatten()->first());
        }
        $this->assertEquals(0, (float) $order->fresh()->refunded_total);
    }

    // ---- helpers -----------------------------------------------------------------

    private function registerFakeGateway(): void
    {
        foreach (['r11-auth', 'other-driver'] as $driver) {
            PaymentMethod::query()->firstOrCreate(['code' => strtoupper($driver)], [
                'name' => 'R11 '.$driver,
                'driver' => $driver,
                'is_enabled' => true,
            ]);
        }

        app(PaymentGatewayRegistry::class)->register(new class implements ChargesSavedMethods, PaymentGateway, RefundsPayments
        {
            public function driver(): string
            {
                return 'r11-auth';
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
                return SavedChargeResult::paid();
            }

            public function refund(Order $order, float $amount, array $payload = []): PaymentCaptureResult
            {
                if (AdminPaymentScreensTest::$refundAnswer) {
                    return AdminPaymentScreensTest::$refundAnswer;
                }
                AdminPaymentScreensTest::$calls[] = 'refund:'.rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');

                return PaymentCaptureResult::paid(['refund' => true]);
            }

            public function captureAuthorizedPayment(Order $order): mixed
            {
                AdminPaymentScreensTest::$calls[] = 'capture:'.$order->id;

                return AdminPaymentScreensTest::$authAnswer;
            }

            public function voidAuthorization(Order $order): mixed
            {
                AdminPaymentScreensTest::$calls[] = 'void:'.$order->id;

                return AdminPaymentScreensTest::$authAnswer;
            }
        });
    }

    private function asSuperAdmin(): Admin
    {
        $admin = Admin::query()->firstOrFail();
        $this->actingAs($admin, 'admin');

        return $admin;
    }

    /** @param  list<string>  $slugs */
    private function staff(array $slugs, string $key): Admin
    {
        $admin = Admin::query()->forceCreate([
            'name' => 'Staff '.$key,
            'email' => $key.'@example.test',
            'password' => Hash::make('StaffPass1!'),
            'is_enabled' => true,
        ]);
        $role = Role::query()->forceCreate(['slug' => 'role-'.$key, 'name' => 'Role '.$key]);
        $ids = collect($slugs)->map(fn (string $slug) => Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'test'],
        )->id)->all();
        $role->permissions()->sync($ids);
        $admin->roles()->sync([$role->id]);

        return $admin->fresh();
    }

    private function saved(Customer $customer, string $reference, bool $default, string $driver = 'r11-auth'): SavedPaymentMethod
    {
        return SavedPaymentMethod::query()->create([
            'customer_id' => $customer->id,
            'driver' => $driver,
            'reference' => $reference,
            'brand' => 'visa',
            'last4' => '4242',
            'exp_month' => 12,
            'exp_year' => (int) now()->addYears(3)->format('Y'),
            'is_default' => $default,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attrs
     * @param  array<string, mixed>|null  $gateway
     */
    private function order(array $attrs = [], ?array $gateway = null): Order
    {
        $address = ['first_name' => 'A', 'line1' => '1 Main', 'city' => 'Austin', 'country_code' => 'US'];

        return Order::createTrusted(array_merge([
            'number' => 'R11-ORD-'.uniqid(),
            'email' => 'r11-order@example.com',
            'status' => 'processing',
            'payment_status' => 'paid',
            'payment_method_id' => PaymentMethod::query()->where('driver', 'r11-auth')->value('id'),
            'currency_code' => 'USD',
            'subtotal' => 50,
            'tax_total' => 0,
            'shipping_total' => 0,
            'discount_total' => 0,
            'grand_total' => 50,
            'billing_address' => $address,
            'shipping_address' => $address,
            'payment_details' => $gateway === null ? [] : ['gateway' => $gateway],
        ], $attrs));
    }

    /**
     * @param  list<float|int>  $totals
     * @return list<OrderItem>
     */
    private function items(Order $order, array $totals): array
    {
        $out = [];
        foreach ($totals as $i => $total) {
            $product = Product::query()->create([
                'type' => 'simple',
                'sku' => 'R11-ITEM-'.$i.'-'.uniqid(),
                'price' => $total,
                'manage_stock' => false,
                'is_enabled' => true,
            ]);
            $out[] = OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'sku' => $product->sku,
                'name' => 'Item '.$i,
                'qty' => 1,
                'unit_price' => $total,
                'total' => $total,
            ]);
        }

        return $out;
    }

    private function activeSubscription(Customer $customer): CustomerSubscription
    {
        ShopSetting::put('payments.charge_saved_methods', true);
        $plan = SubscriptionPlan::query()->create([
            'code' => 'PLAN-'.uniqid(),
            'name' => 'R11 Plan',
            'billing_cycle' => 'monthly',
            'interval_count' => 1,
            'cycle' => 1,
            'frequency' => 'month',
            'price' => 20,
            'is_enabled' => true,
        ]);
        $order = $this->order([
            'customer_id' => $customer->id,
            'email' => $customer->email,
            'grand_total' => 20,
            'subtotal' => 20,
            'amount_paid' => 20,
        ]);
        [$item] = $this->items($order, [20]);
        $item->forceFill(['subscription_plan_id' => $plan->id])->save();
        app(SubscriptionBilling::class)->startFromOrder($order->refresh());

        $sub = CustomerSubscription::query()->where('order_item_id', $item->id)->firstOrFail();
        $this->assertSame(CustomerSubscription::STATUS_ACTIVE, $sub->status);

        return $sub;
    }
}
