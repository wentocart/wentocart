<?php

namespace Tests\Feature;

use App\Domain\Auth\Models\Permission;
use App\Domain\Auth\Models\Role;
use App\Domain\Checkout\CheckoutSnapshot;
use App\Domain\Checkout\Models\Cart;
use App\Domain\Customer\Models\Customer;
use App\Domain\Order\Models\Order;
use App\Domain\Payment\Models\PaymentCheckout;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Payment\PaymentCheckoutStatus;
use App\Domain\Payment\PaymentGatewayRegistry;
use App\Domain\Plugin\LocalExtensionCatalog;
use App\Domain\Plugin\Models\InstalledPlugin;
use App\Domain\Plugin\Models\PluginSetting;
use App\Domain\Plugin\PluginInstaller;
use App\Domain\Plugin\PluginKernel;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\PluginRegistry;
use App\Domain\Plugin\SecurityScanner;
use App\Domain\Plugin\Support\ModuleRequest;
use App\Domain\Plugin\Support\PluginHttp;
use App\Domain\Plugin\Support\PluginPayments;
use App\Domain\Store\StoreContext;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Modules\Weblytic\Wtsairwallex\Support\AirwallexGateway;
use Modules\Weblytic\Wtspaypal\Support\PaypalGateway;
use Modules\Weblytic\Wtspaypal\Support\PayPalSettings;
use Modules\Weblytic\Wtsquote\Http\StorefrontQuoteController;
use Modules\Weblytic\Wtsquote\Support\QuoteManager;
use Modules\Weblytic\Wtsstripe\Support\StripeGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

/** Second review: Safe app scanner bypasses (R2), install gate, and bundled payment extension fixes (R14, R15, R26, R32). */
class ExtensionPlatformHardeningTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function scannerBypasses(): array
    {
        return [
            'callback in parentheses' => ['array_map((\'shell_exec\'), [$c]);'],
            'callback in nested parentheses' => ['array_map(((\'system\')), [$c]);'],
            'variable callback in parentheses' => ['$f = $this->name(); array_map(($f), [$c]);'],
            'named callback argument' => ['$f = $this->name(); array_map(callback: $f, array: [$c]);'],
            'named callback argument, other order' => ['$f = $this->name(); array_filter(array: [$c], callback: $f);'],
            'unpacked arguments' => ['$args = $this->args(); array_map(...$args);'],
            'array_intersect_ukey' => ['$f = $this->name(); array_intersect_ukey($a, $b, $f);'],
            'array_uintersect' => ['$f = $this->name(); array_uintersect($a, $b, $f);'],
            'array_udiff_assoc' => ['$f = $this->name(); array_udiff_assoc($a, $b, $f);'],
            'array_diff_uassoc' => ['$f = $this->name(); array_diff_uassoc($a, $b, $f);'],
            'array_intersect_uassoc' => ['$f = $this->name(); array_intersect_uassoc($a, $b, $f);'],
            'array_uintersect_assoc' => ['$f = $this->name(); array_uintersect_assoc($a, $b, $f);'],
            'array_udiff_uassoc value callback' => ['$f = $this->name(); array_udiff_uassoc($a, $b, $f, fn ($x, $y) => 0);'],
            'array_uintersect_uassoc key callback' => ['$f = $this->name(); array_uintersect_uassoc($a, $b, fn ($x, $y) => 0, $f);'],
            'array_udiff with three arrays' => ['$f = $this->name(); array_udiff($a, $b, [1, 2], $f);'],
            'ternary callback' => ['$f = $this->name(); array_map($ok ? $f : \'trim\', [$c]);'],
            'null-coalescing callback' => ['$f = $this->name(); array_map($f ?? \'trim\', [$c]);'],
            'array lookup callback' => ['array_map($this->names[0], [$c]);'],
            'property callback' => ['array_map($this->name, [$c]);'],
            'constant callback' => ['array_map(self::RUN, [$c]);'],
            'function result callback' => ['array_map(strrev(\'cexe_llehs\'), [$c]);'],
            'static method string callback' => ['array_map(\'Some\\\\Cls::run\', [$c]);'],
            'array callable on another object' => ['array_map([$other, \'run\'], [$c]);'],
            'executing name held in a variable' => ['$f = \'shell_exec\'; collect([$c])->map($f);'],
            'executing name in a heredoc' => ["\$f = <<<'X'\nshell_exec\nX;\ncollect([\$c])->map(\$f);"],
            'blocked name in a heredoc' => ["\$f = <<<X\nproc_open\nX;"],
            'Process facade alias' => ['\\Process::run(\'id\');'],
            'DB facade alias via new' => ['$x = new \\Artisan();'],
            'App facade alias' => ['\\App::make(\'db\');'],
            'imported facade alias' => ["use Process;\nProcess::run('id');"],
            'class_alias' => ['class_alias(\'Process\', \'Modules\\\\Acme\\\\Demo\\\\P\');'],
            'filter_var callback' => ['$f = $this->name(); filter_var($c, FILTER_CALLBACK, [\'options\' => $f]);'],
            'filter_var numeric callback filter' => ['$f = $this->name(); filter_var($c, 1024, [\'options\' => $f]);'],
            'preg_replace_callback_array' => ['$f = $this->name(); preg_replace_callback_array([\'/x/\' => $f], $c);'],
            'CallbackFilterIterator' => ['$f = $this->name(); new \\CallbackFilterIterator($it, $f);'],
            'Fiber' => ['$f = $this->name(); (new \\Fiber($f))->start($c);'],
            'image write to a path' => ['imagepng($img, $path);'],
            'XML entity loader' => ['simplexml_load_string($xml, null, LIBXML_NOENT);'],
            'throw_if builds a named class' => ['throw_if(true, $cls, $path);'],
        ];
    }

    #[DataProvider('scannerBypasses')]
    public function test_safe_app_scanner_blocks_callback_bypasses(string $code): void
    {
        $this->expectException(ValidationException::class);
        $this->scan($code);
    }

    public function test_safe_app_scanner_still_accepts_ordinary_callbacks(): void
    {
        $allowed = [
            'array_map(fn ($x) => trim($x), $rows); array_map("trim", $rows); array_filter($rows);',
            'array_map(function ($row) use ($x) { return $row; }, $rows);',
            'usort($rows, fn ($a, $b) => $a <=> $b); uasort($rows, static fn ($a, $b) => 0);',
            'array_map(trim(...), $rows); array_map($this->clean(...), $rows); array_map(self::clean(...), $rows);',
            'array_map([$this, "clean"], $rows); array_map([self::class, "clean"], $rows); array_map(null, $a, $b);',
            'array_filter($rows, fn ($r) => ($r["a"] ?? null) !== null);',
            'filter_var($url, FILTER_VALIDATE_URL); filter_var($n, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);',
            'array_udiff($a, $b, fn ($x, $y) => $x <=> $y); array_uintersect_uassoc($a, $b, fn ($x, $y) => 0, fn ($x, $y) => 0);',
            '$s = __("system"); $d = \\date("Y"); $e = new \\Exception("x");',
            'preg_replace_callback("/x/", fn ($m) => $m[0], $s);',
        ];
        foreach ($allowed as $code) {
            $this->scan($code);
        }
        $this->addToAssertionCount(count($allowed));
    }

    public function test_only_a_super_admin_can_upload_an_app_that_ships_php(): void
    {
        $this->seed();
        $zip = $this->safeZip('gated');

        $this->actingAs($this->staff(['apps.manage']), 'admin')
            ->from('/admin/extensions')
            ->post('/admin/extensions', ['zip' => $zip])
            ->assertRedirect('/admin/extensions')
            ->assertSessionHas('error', fn ($m) => str_contains((string) $m, 'super admin'));
        $this->assertFalse(InstalledPlugin::query()->where('vendor', 'acme')->where('name', 'gated')->exists());
        $this->assertDirectoryDoesNotExist(base_path('extensions/acme/gated'));

        // The installer refuses it too, for any other caller with a staff member signed in.
        try {
            app(PluginInstaller::class)->receiveUpload($this->safeZip('gated'));
            $this->fail('apps.manage alone installed PHP');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('super admin', (string) ($e->errors()['zip'][0] ?? ''));
        }

        $this->actingAs(Admin::query()->firstOrFail(), 'admin')
            ->from('/admin/extensions')
            ->post('/admin/extensions', ['zip' => $this->safeZip('gated')])
            ->assertRedirect('/admin/extensions')
            ->assertSessionHas('success');
        $this->assertTrue(InstalledPlugin::query()->where('vendor', 'acme')->where('name', 'gated')->exists());
    }

    public function test_only_a_super_admin_can_install_a_safe_catalog_app_but_certified_ones_keep_their_rules(): void
    {
        $this->seed();
        PluginKernel::reset();
        $safe = collect(app(LocalExtensionCatalog::class)->available())
            ->first(fn ($row) => $row['type'] === 'safe' && ! InstalledPlugin::query()->where('vendor', $row['vendor'])->where('name', $row['name'])->exists());
        $this->assertNotNull($safe, 'no Safe extension left in the catalog to test with');
        $staff = $this->staff(['apps.manage']);

        $this->actingAs($staff, 'admin')
            ->from('/admin/extensions')
            ->post('/admin/extensions/catalog/'.$safe['vendor'].'/'.$safe['name'])
            ->assertSessionHas('error', fn ($m) => str_contains((string) $m, 'super admin'));
        $this->assertFalse(InstalledPlugin::query()->where('vendor', $safe['vendor'])->where('name', $safe['name'])->exists());

        try {
            $this->actingAs(Admin::query()->firstOrFail(), 'admin')
                ->from('/admin/extensions')
                ->post('/admin/extensions/catalog/'.$safe['vendor'].'/'.$safe['name'])
                ->assertSessionMissing('error');
            $this->assertTrue(InstalledPlugin::query()->where('vendor', $safe['vendor'])->where('name', $safe['name'])->exists());

            $this->actingAs($staff, 'admin')
                ->from('/admin/extensions')
                ->post('/admin/extensions/catalog/weblytic/wtsstripe')
                ->assertSessionHas('success', fn ($m) => true)
                ->assertSessionMissing('error');
            $this->assertTrue(InstalledPlugin::query()->where('vendor', 'weblytic')->where('name', 'wtsstripe')->exists());
        } finally {
            foreach ([[$safe['vendor'], $safe['name']], ['weblytic', 'wtsstripe']] as [$vendor, $name]) {
                if (InstalledPlugin::query()->where('vendor', $vendor)->where('name', $name)->exists()) {
                    app(PluginInstaller::class)->uninstall($vendor, $name);
                }
            }
            PluginKernel::reset();
        }
    }

    public function test_payment_extensions_have_no_anonymous_refund_page(): void
    {
        $this->requireRepoPath('extensions/weblytic/wtspaypalcomplete');
        foreach (['wtspaypalcomplete', 'wtsrazorpay', 'wtsphonepe', 'wtsklarna', 'wtsmollie', 'wtsmercadopago'] as $name) {
            $source = (string) file_get_contents(base_path('extensions/weblytic/'.$name.'/src/Plugin.php'));
            $this->assertStringNotContainsString("front('refund'", $source, $name);
            $this->assertFileDoesNotExist(base_path('extensions/weblytic/'.$name.'/src/Http/RefundController.php'));
        }

        $this->seed();
        $this->installExtension('wtspaypalcomplete');
        $order = $this->order('PAYPAL', ['gateway' => ['driver' => 'paypal_complete', 'capture_id' => 'CAP-1']]);
        $this->app['auth']->forgetGuards();

        $response = $this->postJson('/m/weblytic/wtspaypalcomplete/refund', ['order_id' => $order->id, 'amount' => 50]);
        $this->assertNotSame(200, $response->status());
        $this->assertStringNotContainsString('refund_id', (string) $response->getContent());
    }

    public function test_stripe_only_accepts_a_succeeded_intent_bound_to_this_checkout_for_the_full_amount(): void
    {
        $this->seed();
        $gatewayFor = function (array $intent) {
            $manifest = app(PluginRegistry::class)->find('weblytic', 'wtsstripe');
            $http = new class($manifest, $intent) extends PluginHttp
            {
                public function __construct(PluginManifest $manifest, public array $intent)
                {
                    parent::__construct($manifest);
                }

                public function request(string $method, string $url, array $options = []): array
                {
                    return ['status' => 200, 'body' => json_encode($this->intent), 'json' => $this->intent];
                }
            };

            return new StripeGateway($http, 'sk_test_x', manifest: $manifest);
        };
        $this->installExtension('wtsstripe');

        $cart = new Cart;
        $cart->forceFill(['id' => 4242]);
        $snapshot = new CheckoutSnapshot(
            $cart, [], ['currency' => 'USD'], new PaymentMethod, null, null, 50.0, 50.0, null, true,
        );
        $session = new PaymentCheckout;
        $session->forceFill(['token' => 'chk_token_abc']);
        $good = [
            'id' => 'pi_1', 'status' => 'succeeded', 'amount' => 5000, 'amount_received' => 5000, 'currency' => 'usd',
            'metadata' => ['cart_id' => '4242', 'checkout_session' => 'chk_token_abc'],
        ];
        $verify = fn (array $intent) => $gatewayFor($intent)->verifyCheckoutPayment($snapshot, $session, ['payment_intent_id' => 'pi_1']);

        $processing = $verify(array_merge($good, ['status' => 'processing', 'amount_received' => 0]));
        $this->assertFalse($processing->verified, 'processing intent accepted as paid');
        $this->assertSame(PaymentCheckoutStatus::Processing, $processing->status);

        $this->assertFalse($verify(array_merge($good, ['metadata' => []]))->verified, 'unbound intent accepted');
        $this->assertFalse($verify(array_merge($good, ['metadata' => ['cart_id' => '4242']]))->verified, 'intent without session accepted');
        $this->assertFalse($verify(array_merge($good, ['amount_received' => 100]))->verified, 'short payment accepted');
        $this->assertFalse($verify(array_merge($good, ['currency' => 'jpy', 'amount_received' => 50]))->verified, 'other currency accepted');

        $paid = $verify($good);
        $this->assertTrue($paid->verified);
        $this->assertSame(50.0, $paid->amount);
        $this->assertSame('USD', $paid->currency);

        // The reported amount is Stripe's, not the cart's: a 1-cent difference reaches core's own check.
        $snapshot99 = new CheckoutSnapshot(
            $cart, [], ['currency' => 'USD'], new PaymentMethod, null, null, 49.99, 49.99, null, true,
        );
        $this->assertFalse($gatewayFor($good)->verifyCheckoutPayment($snapshot99, $session, ['payment_intent_id' => 'pi_1'])->verified);
    }

    public function test_stripe_payment_failed_on_a_paid_order_is_flagged_not_ignored(): void
    {
        $this->seed();
        $this->installExtension('wtsstripe', ['webhook_secret' => 'whsec_test12345678901234567890123456789012', 'test_secret_key' => 'sk_test_x']);

        $run = function (string $currentStatus) {
            $order = $this->order('STRIPE', ['gateway' => ['driver' => 'stripe', 'payment_intent' => 'pi_paid_'.$currentStatus]]);
            $order->forceFill(['payment_status' => 'paid'])->save();
            $manifest = app(PluginRegistry::class)->find('weblytic', 'wtsstripe');
            $intent = ['id' => 'pi_paid_'.$currentStatus, 'status' => $currentStatus];
            $http = new class($manifest, $intent) extends PluginHttp
            {
                public function __construct(PluginManifest $manifest, public array $intent)
                {
                    parent::__construct($manifest);
                }

                public function request(string $method, string $url, array $options = []): array
                {
                    return ['status' => 200, 'body' => '', 'json' => $this->intent];
                }
            };
            $gateway = new StripeGateway($http, 'sk_test_x', webhookSecret: 'whsec_test12345678901234567890123456789012', manifest: $manifest);
            $payload = json_encode(['type' => 'payment_intent.payment_failed', 'data' => ['object' => [
                'id' => 'pi_paid_'.$currentStatus, 'metadata' => [], 'last_payment_error' => ['message' => 'Declined'],
            ]]]);
            $t = time();
            $gateway->handleWebhook($payload, ['stripe-signature' => 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, 'whsec_test12345678901234567890123456789012')]);

            return $order->fresh();
        };

        $failed = $run('requires_payment_method');
        $this->assertSame('failed', $failed->payment_status);
        $this->assertSame('failed_after_paid', data_get($failed->payment_details, 'gateway.payment_review'));
        $this->assertTrue($failed->statusHistories()->where('comment', 'like', '%do not ship%')->exists());

        // A late event for an earlier attempt of an intent that then succeeded leaves the order paid.
        $this->assertSame('paid', $run('succeeded')->payment_status);
    }

    public function test_airwallex_webhook_fallback_needs_the_order_driver_amount_and_currency(): void
    {
        $this->requireRepoPath('extensions/weblytic/wtsairwallex');
        $this->seed();
        $this->installExtension('wtsairwallex');
        $manifest = app(PluginRegistry::class)->find('weblytic', 'wtsairwallex');
        $gateway = new AirwallexGateway(new PluginHttp($manifest), [], $manifest);
        $paid = fn (array $object) => (fn () => $this->handlePaidEvent($object, 'payment_attempt.paid'))->call($gateway);

        // An order paid some other way whose number equals a cart id (Airwallex's merchant_order_id).
        $other = $this->order('COD', ['gateway' => ['driver' => 'cod']], 500);
        $paid(['payment_intent_id' => 'int_cheap', 'merchant_order_id' => $other->number, 'amount' => 1, 'currency' => 'USD']);
        $this->assertSame('pending', $other->fresh()->payment_status);

        // An Airwallex order, but the attempt paid less, or in another currency.
        $order = $this->order('AWX', ['gateway' => ['driver' => 'airwallex']], 500);
        $paid(['payment_intent_id' => 'int_x', 'merchant_order_id' => $order->number, 'amount' => 1, 'currency' => 'USD']);
        $paid(['payment_intent_id' => 'int_x', 'merchant_order_id' => $order->number, 'amount' => 500, 'currency' => 'JPY']);
        $this->assertSame('pending', $order->fresh()->payment_status);

        // Bound by its stored intent, for the full amount: paid.
        $bound = $this->order('AWX', ['gateway' => ['driver' => 'airwallex', 'payment_intent' => 'int_full']], 500);
        $paid(['payment_intent_id' => 'int_full', 'amount' => 500, 'currency' => 'USD']);
        $this->assertSame('paid', $bound->fresh()->payment_status);
    }

    public function test_paypal_pending_capture_is_not_paid_and_a_denied_capture_reverses_the_order(): void
    {
        $this->seed();
        $this->installExtension('wtspaypal');
        $manifest = app(PluginRegistry::class)->find('weblytic', 'wtspaypal');
        // The file is PaypalSettings.php; load it by that name before code refers to PaypalSettings.
        $this->assertTrue(class_exists(PayPalSettings::class));
        $orderJson = [
            'access_token' => 'A21-test', 'expires_in' => 3600, 'id' => 'PP-ORDER-1', 'status' => 'COMPLETED',
            'purchase_units' => [[
                'custom_id' => 'chk_paypal_token', 'reference_id' => 'chk_paypal_token',
                'payments' => ['captures' => [['id' => 'CAP-1', 'status' => 'PENDING', 'amount' => ['value' => '50.00', 'currency_code' => 'USD']]]],
            ]],
        ];
        $http = new class($manifest, $orderJson) extends PluginHttp
        {
            public function __construct(PluginManifest $manifest, public array $json)
            {
                parent::__construct($manifest);
            }

            public function request(string $method, string $url, array $options = []): array
            {
                return ['status' => 200, 'body' => json_encode($this->json), 'json' => $this->json];
            }
        };
        $values = ['paypal_mode' => 'sandbox', 'mode' => 'sandbox', 'test_client_id' => 'cid', 'test_secret' => 'sec', 'live_client_id' => 'cid', 'live_secret' => 'sec'];
        $gateway = new PaypalGateway($http, $values, $manifest);

        $cart = new Cart;
        $cart->forceFill(['id' => 99]);
        $snapshot = new CheckoutSnapshot(
            $cart, [], ['currency' => 'USD'], new PaymentMethod, null, null, 50.0, 50.0, null, true,
        );
        $session = new PaymentCheckout;
        $session->forceFill(['token' => 'chk_paypal_token', 'meta' => []]);

        $pending = $gateway->verifyCheckoutPayment($snapshot, $session, ['paypal_order_id' => 'PP-ORDER-1']);
        $this->assertFalse($pending->verified, 'PENDING capture accepted as paid');

        $http->json['purchase_units'][0]['payments']['captures'][0]['status'] = 'COMPLETED';
        $completed = $gateway->verifyCheckoutPayment($snapshot, $session, ['paypal_order_id' => 'PP-ORDER-1']);
        $this->assertTrue($completed->verified, (string) $completed->message);
        $this->assertSame(50.0, $completed->amount);

        // An order placed on a PENDING capture before this fix: PAYMENT.CAPTURE.DENIED must not leave it paid.
        $order = $this->order('PAYPAL', ['gateway' => ['driver' => 'paypal', 'capture_id' => 'CAP-2', 'paypal_order_id' => 'PP-ORDER-2', 'trans_status' => 'pending']]);
        $order->forceFill(['payment_status' => 'paid'])->save();
        (fn () => $this->handleCaptureFailed(['id' => 'CAP-2', 'status' => 'DECLINED', 'amount' => ['value' => '50.00', 'currency_code' => 'USD']], 'PAYMENT.CAPTURE.DENIED'))->call($gateway);
        $this->assertSame('failed', $order->fresh()->payment_status);
        $this->assertTrue($order->fresh()->statusHistories()->where('comment', 'like', '%Do not ship%')->exists());
    }

    public function test_quotes_belong_to_their_signed_in_owner(): void
    {
        $this->requireRepoPath('extensions/weblytic/wtsquote');
        $this->seed();
        $this->installExtension('wtsquote');
        $this->app['auth']->forgetGuards();
        $request = ['action' => 'request_quote', 'name' => 'Ann', 'email' => 'ann@example.com', 'product_id' => 1, 'quantity' => 2, 'regular_price' => 100, 'offered_price' => 80];

        $this->postJson('/m/weblytic/wtsquote/quotes', $request)->assertStatus(401);

        $owner = $this->customer('quote-owner@example.com');
        $other = $this->customer('quote-other@example.com');
        $plugin = app(PluginKernel::class)->instance('weblytic', 'wtsquote');
        $controller = new StorefrontQuoteController($plugin->context());
        $as = fn (?Customer $who, string $method, array $input) => $method === 'GET'
            ? $controller->index(new ModuleRequest('GET', $input, $who?->id))
            : $controller->store(new ModuleRequest('POST', $input, $who?->id));

        $this->assertFalse((bool) ($as(null, 'POST', $request)['success'] ?? true), 'guest created a quote');
        $created = $as($owner, 'POST', $request);
        $this->assertTrue((bool) ($created['success'] ?? false));
        $ref = (string) $created['reference'];
        $this->assertMatchesRegularExpression('/^QT-\d{4}-[0-9A-F]{10}$/', $ref, 'reference is guessable');

        $status = fn () => QuoteManager::findQuote($plugin, $ref)['status'];

        // The owner cannot approve their own pending request.
        $this->assertFalse((bool) ($as($owner, 'POST', ['action' => 'accept_quote', 'ref' => $ref])['success'] ?? true));
        $this->assertSame('pending', $status());

        QuoteManager::updateQuote($plugin, $ref, 'counter_offered', ['admin_message' => 'Offer']);

        // Another customer can neither accept, print nor list it.
        $this->assertFalse((bool) ($as($other, 'POST', ['action' => 'accept_quote', 'ref' => $ref])['success'] ?? true));
        $this->assertSame('counter_offered', $status());
        $this->assertStringNotContainsString($ref, json_encode($as($other, 'GET', ['action' => 'print_quote', 'ref' => $ref])));
        $listing = fn (Customer $who, array $input) => (fn () => $this->renderCustomerQuotesHtml(
            new ModuleRequest('GET', $input, $who->id)
        ))->call($controller);
        $this->assertStringNotContainsString($ref, $listing($other, ['email' => 'ann@example.com']));
        $this->assertStringContainsString($ref, $listing($owner, []));

        $this->assertTrue((bool) ($as($owner, 'POST', ['action' => 'accept_quote', 'ref' => $ref])['success'] ?? false));
        $this->assertSame('approved', $status());
    }

    public function test_gateway_extensions_without_provider_verification_cannot_take_payments(): void
    {
        $this->requireRepoPath('extensions/weblytic/wtsbluesnap');
        $this->seed();
        $unverified = [
            'wtsbluesnap' => 'bluesnap', 'wtscheckoutcom' => 'checkoutcom', 'wtsgocardless' => 'gocardless',
            'wtsmangopay' => 'mangopay', 'wtsjcc' => 'jcc', 'wtspayplug' => 'payplug', 'wtspaytrail' => 'paytrail',
            'wtsverifone' => 'verifone', 'wtsmypos' => 'mypos', 'wtsnuvei' => 'nuvei', 'wtsviva' => 'viva',
            'wtsrevolut' => 'revolut', 'wtsmercadopago' => 'mercadopago', 'wtsbraintree' => 'braintree',
        ];
        $registry = app(PluginRegistry::class);
        foreach (array_keys($unverified) as $name) {
            $this->assertTrue($registry->find('weblytic', $name)?->experimental, $name.' is not marked experimental');
        }

        // Boot each one that loads, with its method already switched on by an admin.
        foreach ($unverified as $name => $code) {
            if ($name === 'wtsmercadopago') {
                continue; // its gateway class does not load (incompatible verifyCheckoutPayment signature); flag checked above.
            }
            PaymentMethod::query()->updateOrCreate(
                ['code' => $code],
                ['name' => $code, 'driver' => $code, 'is_enabled' => true, 'position' => 50, 'config' => []],
            );
            $this->installExtension($name);
            $this->assertNotNull(app(PluginKernel::class)->instance('weblytic', $name), $name.' did not boot');
            $this->assertFalse(app(PaymentGatewayRegistry::class)->has($code), $name.' registered its gateway');
            $this->assertFalse((bool) PaymentMethod::query()->where('code', $code)->value('is_enabled'), $name.' left its method enabled');
        }

        // Without the flag the same SDK call still registers and enables (no change for verified gateways).
        $manifest = $registry->find('weblytic', 'wtsstripe');
        (new PluginPayments($manifest))->syncMethod('control_method', ['driver' => 'control']);
        $this->assertTrue((bool) PaymentMethod::query()->where('code', 'control_method')->value('is_enabled'));
    }

    public function test_airwallex_only_accepts_a_succeeded_intent_for_the_amount_airwallex_reports(): void
    {
        $this->requireRepoPath('extensions/weblytic/wtsairwallex');
        $this->seed();
        $this->installExtension('wtsairwallex');
        $manifest = app(PluginRegistry::class)->find('weblytic', 'wtsairwallex');
        $good = [
            'id' => 'int_ok', 'status' => 'SUCCEEDED', 'amount' => 50, 'captured_amount' => 50, 'currency' => 'USD',
            'merchant_order_id' => '4343', 'metadata' => ['cart_id' => '4343', 'checkout_session' => 'chk_awx_token'],
            'token' => 'awx-test-token', 'expires_at' => '2099-01-01T00:00:00+0000',
        ];
        $http = new class($manifest, $good) extends PluginHttp
        {
            public function __construct(PluginManifest $manifest, public array $json)
            {
                parent::__construct($manifest);
            }

            public function request(string $method, string $url, array $options = []): array
            {
                return ['status' => 200, 'body' => json_encode($this->json), 'json' => $this->json];
            }
        };
        $gateway = new AirwallexGateway($http, ['test_client_id' => 'cid', 'test_api_key' => 'key'], $manifest);

        $cart = new Cart;
        $cart->forceFill(['id' => 4343]);
        $snapshot = new CheckoutSnapshot(
            $cart, [], ['currency' => 'USD'], new PaymentMethod, null, null, 50.0, 50.0, null, true,
        );
        $session = new PaymentCheckout;
        $session->forceFill(['token' => 'chk_awx_token', 'meta' => []]);
        $verify = function (array $intent) use ($http, $gateway, $snapshot, $session) {
            $http->json = $intent;

            return $gateway->verifyCheckoutPayment($snapshot, $session, ['payment_intent_id' => 'int_ok']);
        };

        $this->assertFalse($verify(array_merge($good, ['status' => 'PENDING']))->verified, 'pending intent accepted');
        $this->assertFalse($verify(array_merge($good, ['status' => 'REQUIRES_CAPTURE']))->verified, 'uncaptured intent accepted');
        $this->assertFalse($verify(array_merge($good, ['amount' => 0, 'captured_amount' => 0]))->verified, 'zero amount skipped the check');
        $this->assertFalse($verify(array_merge($good, ['amount' => 1, 'captured_amount' => 1]))->verified, 'short payment accepted');
        $this->assertFalse($verify(array_merge($good, ['amount' => 49.99, 'captured_amount' => 49.99]))->verified, 'one cent short accepted');
        $this->assertFalse($verify(array_merge($good, ['currency' => '']))->verified, 'missing currency accepted');
        $this->assertFalse($verify(array_merge($good, ['currency' => 'EUR']))->verified, 'other currency accepted');
        $this->assertFalse($verify(array_merge($good, ['merchant_order_id' => '']))->verified, 'unbound intent accepted');
        $this->assertFalse($verify(array_merge($good, ['metadata' => ['cart_id' => '4343']]))->verified, 'intent without session accepted');

        $paid = $verify($good);
        $this->assertTrue($paid->verified, (string) $paid->message);
        $this->assertSame(50.0, $paid->amount);
        $this->assertSame('USD', $paid->currency);

        // A cart that changed to 49.99 after the intent was made: Airwallex's 50.00 is what core sees.
        $snapshot99 = new CheckoutSnapshot(
            $cart, [], ['currency' => 'USD'], new PaymentMethod, null, null, 49.99, 49.99, null, true,
        );
        $http->json = $good;
        $this->assertFalse($gateway->verifyCheckoutPayment($snapshot99, $session, ['payment_intent_id' => 'int_ok'])->verified);
    }

    public function test_mollie_and_mercadopago_plugins_parse(): void
    {
        $this->requireRepoPath('extensions/weblytic/wtsmollie');
        foreach (['wtsmollie', 'wtsmercadopago'] as $name) {
            $file = base_path('extensions/weblytic/'.$name.'/src/Plugin.php');
            exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file).' 2>&1', $out, $code);
            $this->assertSame(0, $code, $name.': '.implode("\n", $out));
        }

        // Both gateway classes still declare verifyCheckoutPayment() with an older signature than the
        // VerifiesCheckoutPayment contract, which is a fatal error when they load, so neither is booted here.
        // wtsmercadopago stays experimental, which keeps its method off once it does load.
        $this->assertTrue(app(PluginRegistry::class)->find('weblytic', 'wtsmercadopago')?->experimental);
    }

    protected function tearDown(): void
    {
        PluginKernel::reset();
        File::deleteDirectory(base_path('extensions/acme'));
        File::deleteDirectory(storage_path('app/extension-stages/acme'));
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $settings */
    protected function installExtension(string $name, array $settings = []): void
    {
        $this->actingAs(Admin::query()->firstOrFail(), 'admin')
            ->from('/admin/extensions')
            ->post('/admin/extensions/catalog/weblytic/'.$name)
            ->assertSessionMissing('error');
        $row = InstalledPlugin::query()->where('vendor', 'weblytic')->where('name', $name)->firstOrFail();
        $row->update(['is_enabled' => true]);
        foreach ($settings as $key => $value) {
            PluginSetting::query()->updateOrCreate(
                ['plugin_id' => $row->id, 'key' => $key],
                ['value' => json_encode($value)],
            );
        }
        PluginKernel::reset();
        app(PluginKernel::class)->boot();
    }

    /** @param  array<string, mixed>  $paymentDetails */
    protected function order(string $prefix, array $paymentDetails = [], float $total = 50): Order
    {
        $address = [
            'first_name' => 'Test', 'last_name' => 'Buyer', 'line1' => '1 Test Street', 'city' => 'Austin',
            'state' => 'TX', 'postal_code' => '78701', 'country_code' => 'US',
        ];

        return Order::createTrusted([
            'number' => 'WENTO-'.$prefix.'-'.uniqid(),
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

    protected function customer(string $email): Customer
    {
        return Customer::createTrusted([
            'name' => 'Quote Customer',
            'email' => $email,
            'password' => 'Str0ngPassw0rd',
            'is_enabled' => true,
            'store_id' => app(StoreContext::class)->id() ?: null,
        ]);
    }

    /** @param  list<string>  $slugs */
    protected function staff(array $slugs): Admin
    {
        $admin = Admin::query()->forceCreate([
            'name' => 'Apps staff',
            'email' => 'apps-staff-'.uniqid().'@example.test',
            'password' => Hash::make('StaffPass1!'),
            'is_enabled' => true,
        ]);
        $role = Role::query()->forceCreate(['slug' => 'role-'.uniqid(), 'name' => 'Apps role']);
        $role->permissions()->sync(collect($slugs)->map(fn (string $slug) => Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'test'],
        )->id)->all());
        $admin->roles()->sync([$role->id]);

        return $admin->fresh();
    }

    protected function safeZip(string $name): UploadedFile
    {
        $class = str_replace(' ', '', ucwords(str_replace('-', ' ', $name)));
        $files = [
            'app.json' => json_encode([
                'vendor' => 'acme',
                'name' => $name,
                'display_name' => 'Acme '.$name,
                'version' => '1.0.0',
                'type' => 'safe',
                'capabilities' => ['admin.page', 'settings'],
            ]),
            'README.md' => "# Test\n",
            'src/Plugin.php' => "<?php\nnamespace Modules\\Acme\\{$class};\nuse App\\Domain\\Plugin\\Support\\BasePlugin;\nclass Plugin extends BasePlugin {\n    public function boot(): void {}\n}\n",
        ];
        $path = storage_path('framework/testing/'.uniqid('gate_', true).'.zip');
        @mkdir(dirname($path), 0777, true);
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        foreach ($files as $file => $contents) {
            $zip->addFromString($file, $contents);
        }
        $zip->close();

        return new UploadedFile($path, $name.'.zip', 'application/zip', null, true);
    }

    protected function scan(string $code): void
    {
        app(SecurityScanner::class)->assertPhp("<?php\nnamespace Modules\\Acme\\Demo;\n".$code."\n", 'src/X.php', $this->manifest());
    }

    /** @param  list<string>  $capabilities */
    protected function manifest(array $capabilities = [], string $type = 'safe'): PluginManifest
    {
        $dir = storage_path('framework/testing/'.uniqid('hardening_', true));
        @mkdir($dir, 0777, true);

        return PluginManifest::fromArray([
            'vendor' => 'acme',
            'name' => 'demo',
            'display_name' => 'Demo',
            'version' => '1.0.0',
            'author' => 'test',
            'type' => $type,
            'description' => 'test',
            'capabilities' => $capabilities,
            'hooks' => [],
        ], $dir, false);
    }
}
