<?php

namespace Tests\Feature\R11;

use App\Domain\Checkout\CheckoutSnapshot;
use App\Domain\Checkout\Models\Cart;
use App\Domain\Customer\Models\Customer;
use App\Domain\Order\Models\Order;
use App\Domain\Payment\Models\PaymentCheckout;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Payment\Models\SavedPaymentMethod;
use App\Domain\Payment\SavedChargeResult;
use App\Domain\Payment\SavedPaymentMethods;
use App\Domain\Plugin\Models\InstalledPlugin;
use App\Domain\Plugin\PluginKernel;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\PluginRegistry;
use App\Domain\Plugin\Support\PluginHttp;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\Weblytic\Wtspaypal\Support\PaypalGateway;
use Tests\TestCase;

/**
 * PayPal (weblytic/wtspaypal) 1.1: vaulted renewals, partial refunds, vault webhooks, authorize-only checkout.
 * All PayPal traffic goes through PluginHttp -> Laravel Http, so Http::fake() stands in for PayPal.
 */
class PaypalExtensionTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api-m.sandbox.paypal.com';

    private PluginManifest $manifest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        PluginKernel::reset();

        $this->actingAs(Admin::query()->firstOrFail(), 'admin')
            ->from('/admin/extensions')
            ->post('/admin/extensions/catalog/weblytic/wtspaypal')
            ->assertSessionMissing('error');
        InstalledPlugin::query()->where('vendor', 'weblytic')->where('name', 'wtspaypal')->update(['is_enabled' => true]);
        PluginKernel::reset();

        $manifest = app(PluginRegistry::class)->find('weblytic', 'wtspaypal');
        $this->assertNotNull($manifest);
        $this->manifest = $manifest;
    }

    public function test_charge_stored_completed_is_paid_and_sends_an_idempotency_request_id(): void
    {
        $order = $this->order(50);
        Http::fake([
            self::API.'/v1/oauth2/token' => $this->token(),
            self::API.'/v2/checkout/orders' => Http::response($this->completedOrder('RENEW-1', 'CAP-R1', 'COMPLETED', 'COMPLETED', 50)),
            '*' => Http::response(['message' => 'unexpected'], 500),
        ]);

        $result = $this->gateway()->chargeStored($order, 'paypal:TOKEN123', ['amount' => 50, 'currency' => 'USD', 'idempotency_key' => 'sub-9-period-3']);

        $this->assertTrue($result->isPaid(), (string) $result->message);
        $this->assertSame('CAP-R1', $result->meta['capture_id']);
        $gateway = $order->fresh()->payment_details['gateway'];
        $this->assertSame('CAP-R1', $gateway['capture_id']);
        $this->assertSame('captured', $gateway['trans_status']);

        Http::assertSent(function (Request $request) {
            if ($request->url() !== self::API.'/v2/checkout/orders') {
                return false;
            }
            $body = $request->data();

            return $request->header('PayPal-Request-Id') === ['charge-sub-9-period-3']
                && data_get($body, 'payment_source.paypal.vault_id') === 'TOKEN123'
                && data_get($body, 'purchase_units.0.amount.value') === '50.00';
        });
    }

    public function test_charge_stored_pending_capture_returns_pending_not_failed(): void
    {
        $order = $this->order(50);
        Http::fake([
            self::API.'/v1/oauth2/token' => $this->token(),
            self::API.'/v2/checkout/orders' => Http::response($this->completedOrder('RENEW-2', 'CAP-R2', 'COMPLETED', 'PENDING', 50)),
        ]);

        $result = $this->gateway()->chargeStored($order, 'card:CARDTOKEN1', ['amount' => 50, 'currency' => 'USD']);

        $this->assertSame(SavedChargeResult::PENDING, $result->status);
        $this->assertTrue($result->isPending());
        $this->assertFalse($result->isPaid());
        $gateway = $order->fresh()->payment_details['gateway'];
        $this->assertSame('pending', $gateway['trans_status']);
        $this->assertFalse($gateway['captured']);
        $this->assertSame('CAP-R2', $gateway['capture_id']);
    }

    public function test_charge_stored_decline_is_failed(): void
    {
        $order = $this->order(50);
        Http::fake([
            self::API.'/v1/oauth2/token' => $this->token(),
            self::API.'/v2/checkout/orders' => Http::response([
                'name' => 'UNPROCESSABLE_ENTITY',
                'details' => [['issue' => 'INSTRUMENT_DECLINED', 'description' => 'The instrument presented was declined.']],
                'message' => 'The requested action could not be performed.',
            ], 422),
        ]);

        $result = $this->gateway()->chargeStored($order, 'paypal:TOKEN123', ['amount' => 50, 'currency' => 'USD']);

        $this->assertSame(SavedChargeResult::FAILED, $result->status);
        $this->assertNotEmpty($result->message);
        $this->assertNull(data_get($order->fresh()->payment_details, 'gateway.capture_id'));
    }

    public function test_two_equal_partial_refunds_both_go_through_with_different_request_ids(): void
    {
        $order = $this->paidOrder(50);
        Http::fake([
            self::API.'/v1/oauth2/token' => $this->token(),
            self::API.'/v2/payments/captures/CAP-PAID/refund' => Http::sequence()
                ->push(['id' => 'REF-1', 'status' => 'COMPLETED'])
                ->push(['id' => 'REF-2', 'status' => 'COMPLETED']),
        ]);

        $first = $this->gateway()->refund($order, 10);
        $second = $this->gateway()->refund($order->fresh(), 10);

        $this->assertSame('paid', $first->status, (string) $first->message);
        $this->assertSame('paid', $second->status, (string) $second->message);
        $this->assertSame('REF-1', $first->meta['refund_id']);
        $this->assertSame('REF-2', $second->meta['refund_id']);

        $ids = [];
        Http::assertSent(function (Request $request) use (&$ids) {
            if (str_ends_with($request->url(), '/refund')) {
                $ids[] = $request->header('PayPal-Request-Id')[0] ?? null;
                $this->assertSame('10.00', data_get($request->data(), 'amount.value'));
            }

            return true;
        });
        $ids = array_values(array_unique(array_filter($ids)));
        $this->assertCount(2, $ids, 'Each partial refund needs its own PayPal-Request-Id or PayPal replays the first.');

        $gateway = $order->fresh()->payment_details['gateway'];
        $this->assertEqualsWithDelta(20.0, (float) $gateway['refunded_amount'], 0.001);
        $this->assertSame(['REF-1', 'REF-2'], $gateway['refund_ids']);
        $this->assertNotSame('refunded', $gateway['trans_status']);
    }

    public function test_refund_over_the_remaining_balance_is_refused_without_calling_paypal(): void
    {
        $order = $this->paidOrder(50, ['refunded_amount' => 30, 'refund_ids' => ['REF-OLD']]);
        Http::fake([
            self::API.'/v1/oauth2/token' => $this->token(),
            self::API.'/v2/payments/captures/*' => Http::response(['id' => 'REF-X', 'status' => 'COMPLETED']),
        ]);

        $result = $this->gateway()->refund($order, 20.01);

        $this->assertSame('failed', $result->status);
        $this->assertStringContainsString('exceeds the refundable balance', (string) $result->message);
        $this->assertStringContainsString('20.00', (string) $result->message);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/refund'));
        $this->assertEqualsWithDelta(30.0, (float) data_get($order->fresh()->payment_details, 'gateway.refunded_amount'), 0.001);

        // The exact remainder still goes through and closes the capture.
        $ok = $this->gateway()->refund($order->fresh(), 20);
        $this->assertSame('paid', $ok->status, (string) $ok->message);
        $this->assertSame('refunded', data_get($order->fresh()->payment_details, 'gateway.trans_status'));
    }

    public function test_vault_payment_token_deleted_webhook_revokes_the_saved_method(): void
    {
        $customer = Customer::factory()->create();
        $other = Customer::factory()->create();
        $doomed = SavedPaymentMethods::remember($customer->id, 'paypal', 'paypal:VAULT-DEL-1', ['brand' => 'paypal']);
        $kept = SavedPaymentMethods::remember($customer->id, 'paypal', 'card:VAULT-KEEP-2', ['brand' => 'visa', 'last4' => '4242']);
        $otherRow = SavedPaymentMethods::remember($other->id, 'paypal', 'paypal:VAULT-OTHER-3');

        $verify = [];
        Http::fake([
            self::API.'/v1/oauth2/token' => $this->token(),
            self::API.'/v1/notifications/verify-webhook-signature' => function (Request $request) use (&$verify) {
                $verify = $request->data();

                return Http::response(['verification_status' => 'SUCCESS']);
            },
        ]);

        $body = json_encode([
            'id' => 'WH-EVT-1',
            'event_type' => 'VAULT.PAYMENT-TOKEN.DELETED',
            'resource' => ['id' => 'VAULT-DEL-1'],
        ], JSON_THROW_ON_ERROR);

        $result = $this->gateway()->handleWebhook($body, $this->webhookHeaders());

        $this->assertTrue($result['ok'], (string) ($result['message'] ?? ''));
        $this->assertSame('WH-PAYPAL-ID-1', $verify['webhook_id'] ?? null);
        $this->assertSame('VAULT.PAYMENT-TOKEN.DELETED', data_get($verify, 'webhook_event.event_type'));
        $this->assertNotNull($doomed->fresh()->revoked_at);
        $this->assertFalse($doomed->fresh()->is_default);
        $this->assertNull($kept->fresh()->revoked_at);
        $this->assertNull($otherRow->fresh()->revoked_at);
    }

    public function test_refund_made_in_the_paypal_account_reaches_the_order(): void
    {
        $order = $this->paidOrder(50.00);
        Http::fake([
            self::API.'/v1/oauth2/token' => $this->token(),
            self::API.'/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS']),
        ]);

        $body = json_encode([
            'id' => 'WH-EVT-REFUND-1',
            'event_type' => 'PAYMENT.CAPTURE.REFUNDED',
            'resource' => [
                'id' => 'REFUND-EXT-1',
                'status' => 'COMPLETED',
                'amount' => ['value' => '20.00', 'currency_code' => 'USD'],
                'links' => [['rel' => 'up', 'href' => self::API.'/v2/payments/captures/CAP-PAID']],
            ],
        ], JSON_THROW_ON_ERROR);

        $result = $this->gateway()->handleWebhook($body, $this->webhookHeaders());

        $this->assertTrue($result['ok'], (string) ($result['message'] ?? ''));
        $this->assertSame($order->number, $result['order_number'] ?? null);
        $this->assertEqualsWithDelta(20.00, (float) $order->fresh()->refunded_total, 0.001);
    }

    public function test_vault_token_deleted_with_a_bad_signature_revokes_nothing(): void
    {
        $customer = Customer::factory()->create();
        $row = SavedPaymentMethods::remember($customer->id, 'paypal', 'paypal:VAULT-DEL-1');
        Http::fake([
            self::API.'/v1/oauth2/token' => $this->token(),
            self::API.'/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'FAILURE']),
        ]);

        $result = $this->gateway()->handleWebhook(json_encode([
            'event_type' => 'VAULT.PAYMENT-TOKEN.DELETED',
            'resource' => ['id' => 'VAULT-DEL-1'],
        ]), $this->webhookHeaders());

        $this->assertFalse($result['ok']);
        $this->assertNull($row->fresh()->revoked_at);
        $this->assertSame(1, SavedPaymentMethod::query()->whereNull('revoked_at')->count());
    }

    public function test_authorize_intent_checkout_verifies_as_authorized_only(): void
    {
        $token = 'chk_paypal_auth_token';
        Http::fake([
            self::API.'/v1/oauth2/token' => $this->token(),
            self::API.'/v2/checkout/orders/PP-AUTH-1' => Http::response([
                'id' => 'PP-AUTH-1',
                'intent' => 'AUTHORIZE',
                'status' => 'COMPLETED',
                'payer' => ['email_address' => 'buyer@example.com', 'payer_id' => 'PAYER1'],
                'purchase_units' => [[
                    'custom_id' => $token,
                    'reference_id' => $token,
                    'payments' => ['authorizations' => [[
                        'id' => 'AUTH-1',
                        'status' => 'CREATED',
                        'amount' => ['value' => '50.00', 'currency_code' => 'USD'],
                        'create_time' => gmdate('c'),
                    ]]],
                ]],
            ]),
        ]);

        $session = new PaymentCheckout;
        $session->forceFill(['token' => $token, 'meta' => []]);

        $result = $this->gateway()->verifyCheckoutPayment($this->snapshot(50), $session, ['paypal_order_id' => 'PP-AUTH-1']);

        $this->assertTrue($result->verified, (string) $result->message);
        $this->assertTrue($result->authorizedOnly, 'AUTHORIZE intent must not be reported as captured money.');
        $this->assertSame('PP-AUTH-1', $result->providerReference);
        $this->assertSame('AUTH-1', $result->paymentProof['authorization_id']);
        $this->assertSame('authorized', data_get($result->meta, 'gateway.authorization_status'));
        $this->assertFalse(data_get($result->meta, 'gateway.captured'));
        $this->assertSame(50.0, $result->amount);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/capture'));
    }

    private function gateway(array $values = []): PaypalGateway
    {
        return new PaypalGateway(new PluginHttp($this->manifest), $values + [
            'paypal_mode' => 'sandbox',
            'test_client_id' => 'AclientIdForTestsOnly_123456',
            'test_secret' => 'EsecretForTestsOnly_123456789',
            'webhook_id' => 'WH-PAYPAL-ID-1',
            'success_status' => 'processing',
        ], $this->manifest);
    }

    private function token(): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['access_token' => 'A21-test-token', 'expires_in' => 3600, 'token_type' => 'Bearer']);
    }

    /** @return array<string, mixed> */
    private function completedOrder(string $id, string $captureId, string $status, string $captureStatus, float $amount): array
    {
        return [
            'id' => $id,
            'status' => $status,
            'purchase_units' => [[
                'payments' => ['captures' => [[
                    'id' => $captureId,
                    'status' => $captureStatus,
                    'amount' => ['value' => number_format($amount, 2, '.', ''), 'currency_code' => 'USD'],
                ]]],
            ]],
        ];
    }

    /** @return array<string, string> */
    private function webhookHeaders(): array
    {
        return [
            'paypal-transmission-id' => 'tx-1',
            'paypal-transmission-time' => gmdate('c'),
            'paypal-transmission-sig' => 'sig-abc',
            'paypal-cert-url' => 'https://api-m.sandbox.paypal.com/v1/notifications/certs/CERT-1',
            'paypal-auth-algo' => 'SHA256withRSA',
        ];
    }

    private function snapshot(float $total): CheckoutSnapshot
    {
        $cart = new Cart;
        $cart->forceFill(['id' => 999999]);

        return new CheckoutSnapshot($cart, [], ['currency' => 'USD'], new PaymentMethod, null, null, $total, $total, null, true);
    }

    /** @param  array<string, mixed>  $gateway */
    private function paidOrder(float $total, array $gateway = []): Order
    {
        $order = $this->order($total, ['gateway' => $gateway + [
            'driver' => 'paypal',
            'capture_id' => 'CAP-PAID',
            'trans_status' => 'captured',
            'captured' => true,
            'currency' => 'USD',
            'amount' => $total,
            'refunded_amount' => 0,
        ]]);
        $order->forceFill(['payment_status' => 'paid'])->save();

        return $order->fresh();
    }

    /** @param  array<string, mixed>  $paymentDetails */
    private function order(float $total, array $paymentDetails = []): Order
    {
        $address = [
            'first_name' => 'Pay', 'last_name' => 'Pal', 'line1' => '1 Test Street', 'city' => 'Austin',
            'state' => 'TX', 'postal_code' => '78701', 'country_code' => 'US',
        ];

        return Order::createTrusted([
            'number' => 'WENTO-PP-'.uniqid(),
            'email' => 'buyer@example.com',
            'status' => 'pending',
            'payment_status' => 'pending',
            'currency_code' => 'USD',
            'subtotal' => $total,
            'tax_total' => 0,
            'shipping_total' => 0,
            'discount_total' => 0,
            'grand_total' => $total,
            'billing_address' => $address,
            'shipping_address' => $address,
            'payment_details' => $paymentDetails,
        ]);
    }
}
