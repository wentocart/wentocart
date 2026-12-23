<?php

namespace Tests\Feature;

use App\Domain\Order\Models\Order;
use App\Domain\Plugin\Models\InstalledPlugin;
use App\Domain\Plugin\Models\PluginSetting;
use App\Domain\Plugin\PluginKernel;
use App\Domain\Plugin\Support\PluginSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Weblytic\Wtsstripe\Plugin;
use Modules\Weblytic\Wtsstripe\Support\StripeGateway;
use Modules\Weblytic\Wtsstripe\Support\StripeOrderSync;
use Modules\Weblytic\Wtsstripe\Support\StripePaymentSync;
use Modules\Weblytic\Wtsstripe\Support\StripeSettings;
use Tests\TestCase;

class WtsstripeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        PluginKernel::reset();
    }

    public function test_password_settings_are_redacted_for_admin_forms(): void
    {
        $this->installStripePlugin([
            'test_secret_key' => 'sk_test_123456789012345678901234567890123456789012345678901234567890',
            'webhook_secret' => 'whsec_test12345678901234567890123456789012',
        ]);

        $manifest = app(\App\Domain\Plugin\PluginRegistry::class)->find('weblytic', 'wtsstripe');
        $this->assertNotNull($manifest);

        $settings = new PluginSettings($manifest);
        $fields = \App\Domain\Plugin\PageDocument::collectFields(Plugin::settingsDocument());
        $values = $settings->allForForm($fields);

        $this->assertSame('', $values['test_secret_key']);
        $this->assertSame('', $values['webhook_secret']);
        $this->assertSame('pk_test_51IwQbyExample', $values['test_publishable_key']);
    }

    public function test_blank_secret_fields_preserve_existing_values_on_save(): void
    {
        $this->installStripePlugin([
            'test_publishable_key' => 'pk_test_51IwQbyExample',
            'test_secret_key' => 'sk_test_123456789012345678901234567890123456789012345678901234567890',
            'webhook_secret' => 'whsec_test12345678901234567890123456789012',
        ]);

        $manifest = app(\App\Domain\Plugin\PluginRegistry::class)->find('weblytic', 'wtsstripe');
        $settings = new PluginSettings($manifest);

        Plugin::persistSettings($settings, [
            'stripe_mode' => 'sandbox',
            'method_name' => ['en' => 'Stripe'], // checkout label is required for the default language
            'test_publishable_key' => 'pk_test_51IwQbyExample',
            'test_secret_key' => '',
            'webhook_secret' => '',
            'form_type' => 'redirect',
            'success_status' => 'processing',
            'fail_cancel_status' => 'cancelled',
            'method_enabled' => true,
        ]);

        $this->assertStringStartsWith('sk_test_', (string) $settings->get('test_secret_key'));
        $this->assertStringStartsWith('whsec_', (string) $settings->get('webhook_secret'));
    }

    public function test_complete_endpoint_rejects_unknown_order(): void
    {
        $this->installStripePlugin();

        $this->postJson('/api/v1/modules/weblytic/wtsstripe/complete', [
            'order' => 'WENTO-MISSING',
            'payment_intent' => 'pi_test_missing',
        ])->assertNotFound();
    }

    public function test_complete_endpoint_rejects_mismatched_payment_intent(): void
    {
        $this->installStripePlugin();
        $order = $this->makeStripeOrder(['gateway' => [
            'driver' => 'stripe',
            'payment_intent' => 'pi_expected123',
        ]]);

        $this->assertDatabaseHas('orders', ['number' => $order->number]);

        $this->postJson('/api/v1/modules/weblytic/wtsstripe/complete', [
            'order' => $order->number,
            'payment_intent' => 'pi_other456',
        ])->assertForbidden();
    }

    public function test_mark_paid_is_idempotent(): void
    {
        $order = $this->makeStripeOrder(['gateway' => ['driver' => 'stripe', 'payment_intent' => 'pi_test']]);
        StripeOrderSync::markPaid($order, ['payment_intent' => 'pi_test'], 'First', 'processing');
        $histories = $order->fresh()->statusHistories()->count();

        StripeOrderSync::markPaid($order->fresh(), ['payment_intent' => 'pi_test'], 'Second', 'processing');

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame($histories, $order->fresh()->statusHistories()->count());
    }

    public function test_webhook_rejects_missing_secret(): void
    {
        $this->installStripePlugin(['webhook_secret' => '']);
        PluginKernel::reset();
        app(PluginKernel::class)->boot();

        $gateway = app(\App\Domain\Payment\PaymentGatewayRegistry::class)->get('stripe');
        $this->assertInstanceOf(StripeGateway::class, $gateway);

        $result = $gateway->handleWebhook('{}', ['stripe-signature' => 't=1,v1=abc']);

        $this->assertFalse($result['ok']);
        $this->assertSame('Webhook secret is not configured.', $result['message']);
    }

    public function test_payment_intent_failed_webhook_marks_order_failed(): void
    {
        $this->installStripePlugin([
            'webhook_secret' => 'whsec_test12345678901234567890123456789012',
        ]);
        PluginKernel::reset();
        app(PluginKernel::class)->boot();

        $order = $this->makeStripeOrder(['gateway' => [
            'driver' => 'stripe',
            'payment_intent' => 'pi_failed123',
        ]]);

        $gateway = app(\App\Domain\Payment\PaymentGatewayRegistry::class)->get('stripe');
        $payload = json_encode([
            'type' => 'payment_intent.payment_failed',
            'data' => [
                'object' => [
                    'id' => 'pi_failed123',
                    'metadata' => ['order_number' => $order->number],
                    'last_payment_error' => ['message' => 'Your card was declined.'],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $timestamp = time();
        $signed = hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_test12345678901234567890123456789012');
        $result = $gateway->handleWebhook($payload, ['stripe-signature' => 't='.$timestamp.',v1='.$signed]);

        $this->assertTrue($result['ok']);
        $this->assertSame('failed', $order->fresh()->payment_status);
    }

    public function test_checkout_session_return_rejects_mismatched_session(): void
    {
        $manifest = $this->installStripePlugin()->context()->manifest();
        $order = $this->makeStripeOrder(['gateway' => [
            'driver' => 'stripe',
            'session_id' => 'cs_expected',
            'form_type' => 'redirect',
        ]]);

        $http = new class($manifest) extends \App\Domain\Plugin\Support\PluginHttp
        {
            public function request(string $method, string $url, array $options = []): array
            {
                return ['status' => 500, 'body' => '', 'json' => []];
            }
        };

        $result = StripePaymentSync::completeCheckoutSession(
            $order,
            'cs_other',
            new \Modules\Weblytic\Wtsstripe\Support\StripeApi($http, 'sk_test_dummy'),
            $manifest,
            'processing',
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function installStripePlugin(array $settings = []): \App\Domain\Plugin\Support\BasePlugin
    {
        $admin = \App\Models\Admin::query()->firstOrFail();
        $this->actingAs($admin, 'admin')
            ->from('/admin/extensions')
            ->post('/admin/extensions/catalog/weblytic/wtsstripe')
            ->assertRedirect('/admin/extensions')
            ->assertSessionHasNoErrors();

        InstalledPlugin::query()
            ->where('vendor', 'weblytic')
            ->where('name', 'wtsstripe')
            ->update(['is_enabled' => true]);

        $manifest = app(\App\Domain\Plugin\PluginRegistry::class)->find('weblytic', 'wtsstripe');
        $this->assertNotNull($manifest);

        $pluginRow = InstalledPlugin::query()
            ->where('vendor', 'weblytic')
            ->where('name', 'wtsstripe')
            ->firstOrFail();

        $values = array_merge([
            'stripe_mode' => StripeSettings::MODE_SANDBOX,
            'test_publishable_key' => 'pk_test_51IwQbyExample',
            'test_secret_key' => 'sk_test_123456789012345678901234567890123456789012345678901234567890',
            'webhook_secret' => '',
            'form_type' => StripeSettings::FORM_REDIRECT,
            'success_status' => 'processing',
            'fail_cancel_status' => 'cancelled',
            'method_enabled' => true,
        ], $settings);

        foreach ($values as $key => $value) {
            PluginSetting::query()->updateOrCreate(
                ['plugin_id' => $pluginRow->id, 'key' => $key],
                ['value' => json_encode($value, JSON_THROW_ON_ERROR)],
            );
        }

        PluginKernel::reset();
        app(PluginKernel::class)->boot();

        $plugin = app(PluginKernel::class)->instance('weblytic', 'wtsstripe');
        $this->assertNotNull($plugin);

        return $plugin;
    }

    /**
     * @param  array<string, mixed>  $paymentDetails
     */
    protected function makeStripeOrder(array $paymentDetails = []): Order
    {
        $address = [
            'first_name' => 'Stripe',
            'last_name' => 'Tester',
            'line1' => '1 Test Street',
            'city' => 'Austin',
            'state' => 'TX',
            'postal_code' => '78701',
            'country_code' => 'US',
        ];

        return Order::createTrusted([
            'number' => 'WENTO-STRIPE-'.uniqid(),
            'email' => 'stripe-test@example.com',
            'status' => 'pending',
            'payment_status' => 'pending',
            'currency_code' => 'USD',
            'subtotal' => 50,
            'tax_total' => 0,
            'shipping_total' => 0,
            'discount_total' => 0,
            'grand_total' => 50,
            'billing_address' => $address,
            'shipping_address' => $address,
            'payment_details' => $paymentDetails,
        ]);
    }
}
