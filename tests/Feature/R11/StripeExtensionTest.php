<?php

namespace Tests\Feature\R11;

use App\Domain\Checkout\CheckoutSnapshot;
use App\Domain\Checkout\Models\Cart;
use App\Domain\Customer\Models\Customer;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Services\PaymentRefundService;
use App\Domain\Payment\Models\PaymentCheckout;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Payment\PaymentCheckoutStatus;
use App\Domain\Payment\PaymentGatewayRegistry;
use App\Domain\Payment\SavedPaymentMethods;
use App\Domain\Plugin\BundledPaymentExtensions;
use App\Domain\Plugin\Models\InstalledPlugin;
use App\Domain\Plugin\PluginKernel;
use App\Domain\Plugin\PluginRegistry;
use App\Domain\Plugin\Support\PluginSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Modules\Weblytic\Wtsstripe\Support\StripeGateway;
use Tests\TestCase;

/** 1.1.0: Stripe saved-card renewals, refunds, dashboard refund sync, detached cards and authorize-only verify. */
class StripeExtensionTest extends TestCase
{
    use RefreshDatabase;

    private const WHSEC = 'whsec_test12345678901234567890123456789012';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        PluginKernel::reset();
    }

    public function test_bundled_install_passes_the_scanner_and_enables_stripe(): void
    {
        $done = app(BundledPaymentExtensions::class)->installAll();

        $this->assertContains('weblytic/wtsstripe', $done);
        $row = InstalledPlugin::query()->where('vendor', 'weblytic')->where('name', 'wtsstripe')->first();
        $this->assertNotNull($row);
        $this->assertTrue((bool) $row->is_enabled);
    }

    public function test_charge_stored_paid_sends_idempotency_key_and_records_the_intent(): void
    {
        $gateway = $this->stripe();
        Http::fake(['api.stripe.com/v1/payment_intents' => Http::response([
            'id' => 'pi_renew_ok', 'status' => 'succeeded', 'amount_received' => 5000, 'currency' => 'usd',
            'latest_charge' => ['id' => 'ch_renew_ok', 'payment_method_details' => ['card' => ['brand' => 'visa', 'last4' => '4242']]],
        ])]);
        $order = $this->order();

        $result = $gateway->chargeStored($order, 'pm_card_visa', ['idempotency_key' => 'sub-7-period-3', 'customer_ref' => 'cus_abc']);

        $this->assertTrue($result->isPaid());
        $this->assertSame('pi_renew_ok', $result->meta['payment_intent']);
        $details = $order->fresh()->payment_details;
        $this->assertSame('pi_renew_ok', data_get($details, 'gateway.payment_intent'));
        $this->assertSame('captured', data_get($details, 'gateway.trans_status'));
        $this->assertSame('ch_renew_ok', data_get($details, 'gateway.charge_id'));

        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://api.stripe.com/v1/payment_intents'
                && $request->hasHeader('Idempotency-Key', 'wtsstripe-renewal-sub-7-period-3')
                && $request['payment_method'] === 'pm_card_visa'
                && $request['customer'] === 'cus_abc'
                && $request['off_session'] === 'true'
                && (int) $request['amount'] === 5000;
        });
    }

    public function test_a_renewal_paid_after_3ds_covers_only_its_own_period(): void
    {
        $gateway = $this->stripe();
        Http::fake(['api.stripe.com/v1/payment_intents' => Http::response([
            'id' => 'pi_next_period', 'status' => 'succeeded', 'amount_received' => 5000, 'currency' => 'usd',
        ])]);
        $customer = Customer::factory()->create();
        $plan = \App\Domain\Subscription\Models\SubscriptionPlan::query()->create([
            'code' => 'PLAN-'.uniqid(), 'name' => 'R11 Monthly', 'billing_cycle' => 'monthly',
            'interval_count' => 1, 'cycle' => 1,
        ]);
        $line = fn (Order $o) => $o->items()->create([
            'subscription_plan_id' => $plan->id, 'sku' => 'SUB-1', 'name' => 'Box', 'qty' => 1,
            'unit_price' => 50, 'tax_rate' => 0, 'tax_amount' => 0, 'total' => 50,
        ]);
        // Last period: the customer confirmed with their bank, and billing already counted it.
        $line($this->order([
            'customer_id' => $customer->id, 'status' => 'processing', 'payment_status' => 'paid', 'amount_paid' => 50,
            'payment_details' => [
                'gateway' => ['driver' => 'stripe', 'payment_intent' => 'pi_last_period', 'settled_after_action' => true],
                'subscription_period_settled' => true,
            ],
        ]));
        $next = $this->order(['customer_id' => $customer->id]);
        $line($next);

        $result = $gateway->chargeStored($next, 'pm_card_visa', ['customer_ref' => 'cus_abc']);

        $this->assertTrue($result->isPaid());
        $this->assertSame('pi_next_period', $result->meta['payment_intent'] ?? null, 'the next period is really charged');
        Http::assertSentCount(1);
    }

    public function test_charge_stored_amount_mismatch_is_not_paid(): void
    {
        $gateway = $this->stripe();
        Http::fake(['api.stripe.com/v1/payment_intents' => Http::response([
            'id' => 'pi_short', 'status' => 'succeeded', 'amount_received' => 100, 'currency' => 'usd',
        ])]);

        $result = $gateway->chargeStored($order = $this->order(), 'pm_card_visa');

        $this->assertFalse($result->isPaid());
        $this->assertSame('amount_mismatch', data_get($order->fresh()->payment_details, 'gateway.trans_status'));
    }

    public function test_charge_stored_needing_3ds_returns_requires_action_with_the_authentication_link(): void
    {
        $gateway = $this->stripe();
        Http::fake(['api.stripe.com/v1/payment_intents' => Http::response(['error' => [
            'code' => 'authentication_required',
            'message' => 'This payment requires authentication.',
            'payment_intent' => ['id' => 'pi_3ds', 'status' => 'requires_action'],
        ]], 402)]);
        $order = $this->order();

        $result = $gateway->chargeStored($order, 'pm_card_3ds');

        $this->assertTrue($result->needsCustomerAction());
        $this->assertStringContainsString('/m/weblytic/wtsstripe/authenticate?order='.rawurlencode($order->number), (string) $result->redirectUrl);
        $this->assertStringContainsString('t='.StripeGateway::authenticationToken($order->number), (string) $result->redirectUrl);
        $fresh = $order->fresh();
        $this->assertSame('requires_action', data_get($fresh->payment_details, 'gateway.trans_status'));
        $this->assertSame('pi_3ds', data_get($fresh->payment_details, 'gateway.payment_intent'));
        $this->assertSame('pending', $fresh->payment_status);
        $this->assertTrue($fresh->statusHistories()->where('comment', 'like', '%3-D Secure%')->exists());
    }

    public function test_charge_stored_decline_fails_with_the_bank_message(): void
    {
        $gateway = $this->stripe();
        Http::fake(['api.stripe.com/v1/payment_intents' => Http::response(['error' => [
            'code' => 'card_declined',
            'decline_code' => 'insufficient_funds',
            'message' => 'Your card has insufficient funds.',
            'payment_intent' => ['id' => 'pi_declined', 'status' => 'requires_payment_method'],
        ]], 402)]);
        $order = $this->order();

        $result = $gateway->chargeStored($order, 'pm_card_declined');

        $this->assertSame('failed', $result->status);
        $this->assertSame('Your card has insufficient funds.', $result->message);
        $this->assertSame('insufficient_funds', data_get($order->fresh()->payment_details, 'gateway.decline_code'));
        $this->assertSame('failed', data_get($order->fresh()->payment_details, 'gateway.trans_status'));
    }

    public function test_charge_stored_refuses_non_stripe_references_without_calling_stripe(): void
    {
        $gateway = $this->stripe();
        Http::fake();

        $this->assertSame('failed', $gateway->chargeStored($this->order(), 'BA-paypal-token')->status);
        Http::assertNothingSent();
    }

    public function test_refund_over_what_stripe_can_refund_is_refused_without_a_refund_call(): void
    {
        $gateway = $this->stripe();
        $this->fakeIntent('pi_over', amountRefunded: 4000);
        $order = $this->paidOrder('pi_over');

        $result = $gateway->refund($order, 20.0);

        $this->assertSame('failed', $result->status);
        $this->assertStringContainsString('at most 10.00 USD', (string) $result->message);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/v1/refunds'));

        // Through the admin refund service the refusal surfaces and nothing is recorded.
        try {
            app(PaymentRefundService::class)->refundAmount($order, 20.0, 'Too much');
            $this->fail('Over-refund was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment', $e->errors());
        }
        $this->assertSame(0.0, (float) $order->fresh()->refunded_total);
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_partial_refunds_track_refunded_amount_with_distinct_idempotency_keys(): void
    {
        $this->stripe();
        $this->fakeIntent('pi_partial', refundIds: ['re_one', 're_two']);
        $order = $this->paidOrder('pi_partial');
        $refunds = app(PaymentRefundService::class);

        $refunds->refundAmount($order, 10.0, 'First part');
        $refunds->refundAmount($order->fresh(), 15.0, 'Second part');

        $fresh = $order->fresh();
        $this->assertSame(25.0, (float) $fresh->refunded_total);
        $this->assertSame('partially_refunded', $fresh->payment_status);
        $this->assertSame(25.0, (float) data_get($fresh->payment_details, 'gateway.refunded_amount'));
        $this->assertCount(2, (array) data_get($fresh->payment_details, 'gateway.refunds'));
        $this->assertSame('re_two', data_get($fresh->payment_details, 'gateway.last_refund_id'));

        $keys = [];
        Http::assertSent(function (Request $r) use (&$keys) {
            if (str_ends_with($r->url(), '/v1/refunds')) {
                $keys[] = $r->header('Idempotency-Key')[0] ?? '';
            }

            return true;
        });
        $this->assertCount(2, $keys);
        $this->assertNotSame($keys[0], $keys[1]);
    }

    public function test_dashboard_refund_webhook_is_recorded_once(): void
    {
        $gateway = $this->stripe();
        Http::fake();
        $order = $this->paidOrder('pi_dash');

        $event = $this->chargeRefundedEvent('pi_dash', 3000, ['re_dash1']);
        $first = $this->deliver($gateway, $event);
        $second = $this->deliver($gateway, $event);

        $this->assertTrue($first['ok']);
        $this->assertSame('Dashboard refund recorded', $first['message']);
        $this->assertSame('Refund already recorded', $second['message']);
        $fresh = $order->fresh();
        $this->assertSame(30.0, (float) $fresh->refunded_total);
        $this->assertSame('partially_refunded', $fresh->payment_status);
        $this->assertSame(1, $fresh->statusHistories()->where('comment', 'like', '%Stripe dashboard%')->count());
        // Recording a refund that already happened at Stripe never asks Stripe to refund again.
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/v1/refunds'));
    }

    public function test_charge_refunded_webhook_after_an_admin_refund_is_not_double_counted(): void
    {
        $gateway = $this->stripe();
        $this->fakeIntent('pi_admin', refundIds: ['re_admin']);
        $order = $this->paidOrder('pi_admin');

        app(PaymentRefundService::class)->refundAmount($order, 20.0, 'Admin refund');
        $this->assertSame(20.0, (float) $order->fresh()->refunded_total);

        // Stripe echoes the admin refund back as charge.refunded with the same running total.
        $echo = $this->deliver($gateway, $this->chargeRefundedEvent('pi_admin', 2000, ['re_admin']));
        $this->assertSame('Refund already recorded', $echo['message']);
        $this->assertSame(20.0, (float) $order->fresh()->refunded_total);

        // A later dashboard refund of 5.00 brings Stripe's total to 25.00: only the 5.00 difference is added.
        $this->deliver($gateway, $this->chargeRefundedEvent('pi_admin', 2500, ['re_admin', 're_dash']));
        $fresh = $order->fresh();
        $this->assertSame(25.0, (float) $fresh->refunded_total);
        $this->assertSame(25.0, (float) data_get($fresh->payment_details, 'gateway.refunded_amount'));
        Http::assertSentCount(2); // one intent lookup and one refund, both from the admin refund
    }

    public function test_payment_method_detached_webhook_revokes_only_that_saved_card(): void
    {
        $gateway = $this->stripe();
        $customer = Customer::factory()->create();
        $detached = SavedPaymentMethods::remember($customer->id, 'stripe', 'pm_gone', ['brand' => 'visa', 'last4' => '4242']);
        $kept = SavedPaymentMethods::remember($customer->id, 'stripe', 'pm_kept', ['brand' => 'visa', 'last4' => '1111']);

        $result = $this->deliver($gateway, ['type' => 'payment_method.detached', 'data' => ['object' => ['id' => 'pm_gone', 'object' => 'payment_method']]]);

        $this->assertSame('Saved payment method revoked', $result['message']);
        $this->assertNotNull($detached->fresh()->revoked_at);
        $this->assertFalse($detached->fresh()->is_default);
        $this->assertNull($kept->fresh()->revoked_at);

        $again = $this->deliver($gateway, ['type' => 'payment_method.detached', 'data' => ['object' => ['id' => 'pm_gone']]]);
        $this->assertSame('Not saved here', $again['message']);
    }

    public function test_webhook_with_a_bad_signature_changes_nothing(): void
    {
        $gateway = $this->stripe();
        $customer = Customer::factory()->create();
        $saved = SavedPaymentMethods::remember($customer->id, 'stripe', 'pm_safe');
        $payload = json_encode(['type' => 'payment_method.detached', 'data' => ['object' => ['id' => 'pm_safe']]]);
        $t = time();

        $result = $gateway->handleWebhook($payload, ['stripe-signature' => 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, 'whsec_wrong')]);

        $this->assertFalse($result['ok']);
        $this->assertNull($saved->fresh()->revoked_at);
    }

    public function test_verify_on_a_manual_capture_intent_returns_authorized(): void
    {
        $gateway = $this->stripe();
        $intent = [
            'id' => 'pi_auth', 'status' => 'requires_capture', 'capture_method' => 'manual',
            'amount' => 5000, 'amount_capturable' => 5000, 'amount_received' => 0, 'currency' => 'usd',
            'metadata' => ['cart_id' => '4242', 'checkout_session' => 'chk_auth'],
        ];
        Http::fake(['api.stripe.com/v1/payment_intents/*' => Http::sequence()
            ->push($intent)
            ->push(array_merge($intent, ['capture_method' => 'automatic']))]);
        [$snapshot, $session] = $this->checkout();

        $result = $gateway->verifyCheckoutPayment($snapshot, $session, ['payment_intent_id' => 'pi_auth']);

        $this->assertTrue($result->verified);
        $this->assertTrue($result->authorizedOnly);
        $this->assertSame(PaymentCheckoutStatus::Paid, $result->status);
        $this->assertSame(50.0, $result->amount);
        $this->assertSame('USD', $result->currency);
        $this->assertSame('authorized', data_get($result->meta, 'gateway.authorization_status'));
        $this->assertSame(50.0, (float) data_get($result->meta, 'gateway.authorized_amount'));
        $this->assertFalse((bool) data_get($result->meta, 'gateway.captured'));

        // An automatic-capture intent stuck in requires_capture is not a payment.
        $this->assertFalse($gateway->verifyCheckoutPayment($snapshot, $session, ['payment_intent_id' => 'pi_auth'])->verified);
    }

    // -------------------------------------------------------------------------------------------------------------

    private function stripe(): StripeGateway
    {
        $this->assertContains('weblytic/wtsstripe', app(BundledPaymentExtensions::class)->installAll());
        $manifest = app(PluginRegistry::class)->find('weblytic', 'wtsstripe');
        (new PluginSettings($manifest))->fill([
            'stripe_mode' => 'sandbox',
            'test_publishable_key' => 'pk_test_51IwQbyExample',
            'test_secret_key' => 'sk_test_123456789012345678901234567890123456789012345678901234567890',
            'webhook_secret' => self::WHSEC,
            'method_enabled' => true,
        ]);
        PluginKernel::reset();
        app(PluginKernel::class)->boot();

        $gateway = app(PaymentGatewayRegistry::class)->get('stripe');
        $this->assertInstanceOf(StripeGateway::class, $gateway);

        return $gateway;
    }

    /** @param  list<string>  $refundIds */
    private function fakeIntent(string $intent, int $amountRefunded = 0, array $refundIds = ['re_test']): void
    {
        $sequence = Http::sequence();
        foreach ($refundIds as $id) {
            $sequence->push(['id' => $id, 'status' => 'succeeded', 'object' => 'refund']);
        }
        Http::fake([
            'api.stripe.com/v1/payment_intents/'.$intent.'*' => Http::response([
                'id' => $intent, 'status' => 'succeeded', 'amount' => 5000, 'currency' => 'usd',
                'latest_charge' => ['id' => 'ch_'.$intent, 'amount' => 5000, 'amount_captured' => 5000, 'amount_refunded' => $amountRefunded],
            ]),
            'api.stripe.com/v1/refunds' => $sequence,
        ]);
    }

    private function order(array $attributes = []): Order
    {
        $address = [
            'first_name' => 'Stripe', 'last_name' => 'Tester', 'line1' => '1 Test Street', 'city' => 'Austin',
            'state' => 'TX', 'postal_code' => '78701', 'country_code' => 'US',
        ];

        return Order::createTrusted(array_merge([
            'number' => 'WENTO-R11S-'.uniqid(),
            'email' => 'stripe-r11@example.com',
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method_id' => PaymentMethod::query()->where('driver', 'stripe')->value('id'),
            'currency_code' => 'USD',
            'subtotal' => 50,
            'tax_total' => 0,
            'shipping_total' => 0,
            'discount_total' => 0,
            'grand_total' => 50,
            'billing_address' => $address,
            'shipping_address' => $address,
            'payment_details' => [],
        ], $attributes));
    }

    private function paidOrder(string $intent): Order
    {
        $this->assertNotNull(PaymentMethod::query()->where('driver', 'stripe')->value('id'), 'Stripe payment method was not synced.');

        return $this->order([
            'status' => 'processing',
            'payment_status' => 'paid',
            'amount_paid' => 50,
            'payment_details' => ['gateway' => ['driver' => 'stripe', 'payment_intent' => $intent, 'captured' => true]],
        ]);
    }

    /** @param  list<string>  $refundIds */
    private function chargeRefundedEvent(string $intent, int $amountRefunded, array $refundIds): array
    {
        return ['type' => 'charge.refunded', 'data' => ['object' => [
            'id' => 'ch_'.$intent,
            'object' => 'charge',
            'payment_intent' => $intent,
            'currency' => 'usd',
            'amount' => 5000,
            'amount_refunded' => $amountRefunded,
            'refunds' => ['data' => array_map(fn ($id) => ['id' => $id, 'status' => 'succeeded'], $refundIds)],
        ]]];
    }

    /** @return array<string, mixed> */
    private function deliver(StripeGateway $gateway, array $event): array
    {
        $payload = json_encode($event, JSON_THROW_ON_ERROR);
        $t = time();

        return $gateway->handleWebhook($payload, ['stripe-signature' => 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, self::WHSEC)]);
    }

    /** @return array{0: CheckoutSnapshot, 1: PaymentCheckout} */
    private function checkout(): array
    {
        $cart = new Cart;
        $cart->forceFill(['id' => 4242]);
        $snapshot = new CheckoutSnapshot($cart, [], ['currency' => 'USD'], new PaymentMethod, null, null, 50.0, 50.0, null, true);
        $session = new PaymentCheckout;
        $session->forceFill(['token' => 'chk_auth']);

        return [$snapshot, $session];
    }
}
