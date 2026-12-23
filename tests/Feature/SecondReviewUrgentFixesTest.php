<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\Product;
use App\Domain\Checkout\CheckoutSnapshot;
use App\Domain\Customer\Models\Customer;
use App\Domain\Customer\Support\CustomerCsvSchema;
use App\Domain\Order\Models\Order;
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
use App\Domain\Shipping\Models\ShippingMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Second review, urgent: R1 (gateway secrets on checkout options), R3 (default customer password), R8 (finalize response). */
class SecondReviewUrgentFixesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function checkout_options_never_return_payment_or_shipping_config(): void
    {
        $this->seed();
        $method = PaymentMethod::query()->where('is_enabled', true)->firstOrFail();
        $method->config = array_merge((array) $method->config, ['secret' => 'R1-PAY-SECRET', 'webhook_secret' => 'R1-HOOK']);
        $method->rules = ['customer_ids' => [987654]];
        $method->save();
        $ship = ShippingMethod::query()->where('is_enabled', true)->firstOrFail();
        $ship->config = array_merge((array) $ship->config, ['api_password' => 'R1-SHIP-SECRET']);
        $ship->save();

        $res = $this->getJson('/api/v1/checkout/options')->assertOk();
        $body = $res->getContent();

        $this->assertStringNotContainsString('R1-PAY-SECRET', $body);
        $this->assertStringNotContainsString('R1-HOOK', $body);
        $this->assertStringNotContainsString('R1-SHIP-SECRET', $body);
        $this->assertStringNotContainsString('987654', $body);
        $this->assertNotEmpty($res->json('payment_methods'));
        $this->assertArrayHasKey('name', $res->json('payment_methods.0'));
    }

    #[Test]
    public function payment_and_shipping_models_hide_config_when_serialised(): void
    {
        $this->seed();
        $this->assertArrayNotHasKey('config', PaymentMethod::query()->firstOrFail()->toArray());
        $this->assertArrayNotHasKey('rules', PaymentMethod::query()->firstOrFail()->toArray());
        $this->assertArrayNotHasKey('config', ShippingMethod::query()->firstOrFail()->toArray());
    }

    #[Test]
    public function customers_created_by_staff_do_not_get_the_password_password(): void
    {
        $this->seed();
        $admin = \App\Models\Admin::query()->firstOrFail();
        $this->actingAs($admin, 'admin')->post('/admin/orders/customers', [
            'name' => 'New Buyer', 'email' => 'staff-made-r3@example.test', 'line1' => '1 Main',
            'city' => 'Austin', 'country_code' => 'US',
        ]);
        $customer = Customer::query()->where('email', 'staff-made-r3@example.test')->firstOrFail();
        $this->assertFalse(Hash::check('password', (string) $customer->getRawOriginal('password')));

        // The CSV import (its upsert needs MySQL/Postgres) must not use a fixed password either.
        $source = (string) file_get_contents(app_path('Domain/Customer/Support/CustomerCsvSchema.php'));
        $this->assertStringNotContainsString("Hash::make('password')", $source);
    }

    #[Test]
    public function reset_command_replaces_existing_default_passwords(): void
    {
        $this->seed();
        $victim = Customer::factory()->create(['email' => 'legacy-r3@example.test']);
        DB::table('customers')->where('id', $victim->id)->update(['password' => Hash::make('password')]);
        $other = Customer::factory()->create(['email' => 'fine-r3@example.test', 'password' => 'A-different-Passw0rd!']);
        $otherHash = (string) DB::table('customers')->where('id', $other->id)->value('password');

        $this->artisan('wento:security:reset-default-passwords', ['--dry-run' => true])->assertSuccessful();
        $this->assertTrue(Hash::check('password', (string) DB::table('customers')->where('id', $victim->id)->value('password')));

        $this->artisan('wento:security:reset-default-passwords')->assertSuccessful();

        $this->assertFalse(Hash::check('password', (string) DB::table('customers')->where('id', $victim->id)->value('password')));
        $this->assertSame($otherHash, (string) DB::table('customers')->where('id', $other->id)->value('password'));
    }

    #[Test]
    public function finalize_response_is_cleaned_like_place(): void
    {
        $this->seed();
        app(PaymentGatewayRegistry::class)->register(new class implements PaymentGateway, PreparesCheckoutPayment, VerifiesCheckoutPayment
        {
            public function driver(): string { return 'r8pf'; }
            public function checkoutLifecycle(): CheckoutLifecycle { return CheckoutLifecycle::PaymentFirst; }
            public function capture(Order $order, array $payload = []): PaymentCaptureResult { return PaymentCaptureResult::paid(); }
            public function supportsTransactionalCapture(): bool { return false; }
            public function prepareCheckoutPayment(CheckoutSnapshot $snapshot, PaymentCheckout $session): PaymentCheckoutResult
            {
                return PaymentCheckoutResult::requiresAction($session->token);
            }
            public function verifyCheckoutPayment(CheckoutSnapshot $snapshot, PaymentCheckout $session, array $paymentProof): PaymentVerificationResult
            {
                return PaymentVerificationResult::paid('pi_'.$session->token, $paymentProof, [], (float) $session->amount, (string) $session->currency_code);
            }
        });
        $method = PaymentMethod::query()->create(['code' => 'r8pf', 'name' => 'R8', 'driver' => 'r8pf', 'is_enabled' => true, 'position' => 99, 'config' => ['secret' => 'R8-SECRET']]);
        $product = Product::query()->where('sku', 'DEMO-001')->firstOrFail();
        $product->forceFill(['cost_price' => 12.34])->save();
        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();
        $shipping = ShippingMethod::query()->where('is_enabled', true)->firstOrFail();
        $address = ['first_name' => 'Ada', 'last_name' => 'B', 'line1' => '1 Main', 'city' => 'Austin', 'state' => 'TX', 'postal_code' => '78701', 'country_code' => 'US'];
        $token = (string) $this->postJson('/api/v1/checkout', [
            'email' => 'r8@example.test', 'payment_method_id' => $method->id, 'shipping_method_id' => $shipping->id,
            'billing_address' => $address, 'shipping_address' => $address,
        ])->assertOk()->json('session_token');

        $res = $this->postJson('/api/v1/checkout/finalize', ['session_token' => $token, 'payment_proof' => ['ok' => true]])->assertCreated();
        $body = $res->getContent();

        $this->assertNotNull($res->json('order.number'));
        $this->assertStringNotContainsString('R8-SECRET', $body);
        $this->assertStringNotContainsString('cost_price', $body);
    }
}
