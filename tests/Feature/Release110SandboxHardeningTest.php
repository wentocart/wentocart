<?php

namespace Tests\Feature;

use App\Domain\Auth\Services\CustomerImpersonationService;
use App\Domain\Auth\SocialCustomerAuthenticator;
use App\Domain\Customer\Models\Customer;
use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\HookCatalog;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\SecurityScanner;
use App\Domain\Plugin\Support\ModuleOrdersWrite;
use App\Domain\Plugin\Support\ModuleQuery;
use App\Domain\Plugin\Support\ModuleRequest;
use App\Domain\Plugin\Support\PluginHooks;
use App\Domain\Plugin\Support\PluginResponse;
use App\Domain\Plugin\Support\SecretColumns;
use App\Models\Admin;
use App\Support\Hooks\HookManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Regression tests for the extension sandbox and data-access fixes in the 1.1.0 review. */
class Release110SandboxHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        HookManager::flush();
    }

    public function test_scanner_blocks_indirect_calls_and_core_access_from_safe_apps(): void
    {
        $blocked = [
            '\exec("id");',
            '"system"("id");',
            'array_map("system", ["id"]);',
            'collect(["id"])->map("system");',
            '$c = "Illum"."inate\\\\Support\\\\Facades\\\\DB"; $c::table("users");',
            'use function exec as run;',
            '($f)("id");',
            'new $cls();',
            '$o->$m();',
            'config("database.connections");',
            'app("db");',
            'auth("customer")->user();',
            'use Symfony\Component\HttpFoundation\BinaryFileResponse;',
            'new \GuzzleHttp\Client();',
            'use App\Domain\Plugin\Support\PluginSettings; new PluginSettings($m);',
            'use App\Domain\Plugin\Support\ModuleBuses; ModuleBuses::slot($m, "x", fn () => 1);',
            '$z = new ZipArchive();',
        ];
        foreach ($blocked as $code) {
            try {
                $this->scan($code, 'safe');
                $this->fail('Not blocked: '.$code);
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $allowed = [
            '$this->config("x"); $name = $this->ctx->shop()->name();',
            'array_map(fn ($x) => trim($x), $rows); array_map("trim", $rows);',
            'use App\Domain\Plugin\Support\PluginResponse; return PluginResponse::json([]);',
            'use App\Domain\Plugin\Support\ModuleController; class A extends ModuleController {}',
            'use App\Domain\Plugin\Capabilities; $c = Capabilities::ORDERS_READ;',
            '$s = __("system"); $t = ["file", "mail", "config"];',
            '$send = function () { return 1; }; $send();',
            'if ($e::class === "x") {} $obj->{$field} = 1;',
        ];
        foreach ($allowed as $code) {
            $this->scan($code, 'safe');
        }
    }

    public function test_scanner_still_blocks_string_built_core_classes_in_certified_apps(): void
    {
        $this->expectException(ValidationException::class);
        $this->scan('$events = "Illuminate"."\\\\Support\\\\Facades\\\\Event"; $events::listen("x", fn () => 1);', 'certified');
    }

    public function test_every_bundled_extension_passes_the_scanner(): void
    {
        $scanner = app(SecurityScanner::class);
        $checked = 0;
        foreach (glob(base_path('extensions/*/*/app.json')) ?: [] as $json) {
            $manifest = PluginManifest::fromArray(json_decode((string) file_get_contents($json), true), dirname($json), true);
            $scanner->assertSafeTree(dirname($json), $manifest);
            $checked++;
        }
        $this->assertGreaterThan(0, $checked);
    }

    public function test_module_query_hides_secret_columns_and_pages_with_a_stable_cursor(): void
    {
        $customer = $this->customer();
        $customer->forceFill(['totp_secret' => 'SECRET', 'sandbox_payment_token' => 'tok_1'])->save();

        $query = new ModuleQuery($this->manifest(['customers.read']));
        $row = $query->rows('customers', ['id', 'email', 'totp_secret', 'sandbox_payment_token', 'password'], 1, ['id' => $customer->id])[0];
        $this->assertSame(['id', 'email'], array_keys($row));

        $this->assertTrue(SecretColumns::isSecret('payout_bank_account'));
        $this->assertTrue(SecretColumns::isSecret('payout_upi_id'));
        $this->assertFalse(SecretColumns::isSecret('email'));

        $first = $query->rowsAfter('customers', ['email'], null, 0, 1);
        $this->assertArrayHasKey('id', $first[0]);
        $next = $query->rowsAfter('customers', ['email'], (string) $first[0]['updated_at'], (int) $first[0]['id'], 50);
        $this->assertNotContains($first[0]['id'], array_column($next, 'id'));

        $this->expectException(InvalidArgumentException::class);
        $query->rows('customers', ['id'], 5, ['password' => 'x']);
    }

    public function test_safe_apps_cannot_declare_sign_in_refund_or_price_powers(): void
    {
        foreach ([Capabilities::AUTH_MAGIC_LOGIN, Capabilities::AUTH_IMPERSONATE, Capabilities::ORDERS_REFUND, Capabilities::ADMIN_ASSETS_GLOBAL] as $capability) {
            try {
                $this->manifest([$capability]);
                $this->fail('Safe app declared '.$capability);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        $this->manifest(['hook.listen'], [HookCatalog::FILTER_CHECKOUT_TOTALS]);
    }

    public function test_gateway_refunds_need_the_refund_capability(): void
    {
        $this->expectExceptionMessage('orders.refund');
        (new ModuleOrdersWrite($this->manifest(['orders.write'])))->refundViaGateway(999999, 5);
    }

    public function test_extension_hook_listeners_get_plain_arrays_without_secrets(): void
    {
        $customer = $this->customer();
        $customer->forceFill(['totp_secret' => 'SECRET'])->save();
        $seen = null;
        (new PluginHooks($this->manifest(['hook.listen'], [HookCatalog::CHECKOUT_ORDER_PLACED])))
            ->listen(HookCatalog::CHECKOUT_ORDER_PLACED, function (array $payload) use (&$seen) {
                $seen = $payload;

                return $payload;
            });

        $result = HookManager::fire(HookCatalog::CHECKOUT_ORDER_PLACED, ['customer' => $customer, 'id' => 5]);

        $this->assertIsArray($seen['customer']);
        $this->assertArrayNotHasKey('totp_secret', $seen['customer']);
        $this->assertArrayNotHasKey('password', $seen['customer']);
        // Core still gets its model back after the listener runs.
        $this->assertInstanceOf(Customer::class, $result['customer']);
    }

    public function test_social_login_links_an_existing_account_only_with_a_verified_email(): void
    {
        $customer = $this->customer();
        $profile = ['provider' => 'github', 'provider_id' => '999', 'email' => $customer->email];

        try {
            app(SocialCustomerAuthenticator::class)->authenticate($profile);
            $this->fail('Linked an account without a verified email.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('already exists', $e->getMessage());
        }

        $result = app(SocialCustomerAuthenticator::class)->authenticate($profile + ['email_verified' => true]);
        $this->assertContains($result['status'], ['authenticated', 'mfa_required', 'disabled']);
    }

    public function test_impersonation_needs_the_customer_permission(): void
    {
        $admin = new Admin;
        $admin->forceFill(['name' => 'Clerk', 'email' => 'clerk@example.com', 'password' => 'x', 'is_enabled' => true])->save();

        $this->expectException(HttpException::class);
        app(CustomerImpersonationService::class)->start($this->customer(), $admin);
    }

    public function test_module_request_knows_the_guest_visitor_without_a_cart(): void
    {
        $request = ModuleRequest::capture('get', ['_token' => 'x', 'page' => '2']);

        $this->assertSame('GET', $request->method);
        $this->assertNull($request->customerId());
        $this->assertNull($request->cartId());
        $this->assertSame(2, $request->integer('page'));
    }

    public function test_plugin_response_only_redirects_within_the_shop_and_never_serves_markup_as_a_file(): void
    {
        $this->assertSame(302, PluginResponse::redirect('/account')->getStatusCode());
        $this->assertSame('attachment; filename="a.csv"', PluginResponse::csv([['=1+1', 'x']], 'a.csv')->headers->get('Content-Disposition'));
        $this->assertStringContainsString("\"'=1+1\"", PluginResponse::csv([['=1+1']], 'a.csv')->getContent());

        foreach (['//evil.example', 'https://evil.example', '/\\evil.example'] as $target) {
            try {
                PluginResponse::redirect($target);
                $this->fail('Redirected to '.$target);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        PluginResponse::file('<script>alert(1)</script>', 'x.html', 'text/html');
    }

    public function test_storefront_keeps_payment_features_off_without_payment_apps(): void
    {
        $this->get('/')->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
    }

    protected function customer(): Customer
    {
        return Customer::query()->where('email', 'shopper@example.com')->first() ?? Customer::createTrusted([
            'name' => 'Shop Per',
            'email' => 'shopper@example.com',
            'password' => 'Str0ngPassw0rd',
            'is_enabled' => true,
            'store_id' => app(\App\Domain\Store\StoreContext::class)->id() ?: null,
        ]);
    }

    protected function scan(string $code, string $type): void
    {
        app(SecurityScanner::class)->assertPhp("<?php\nnamespace Modules\\Acme\\Demo;\n".$code."\n", 'src/X.php', $this->manifest([], [], $type));
    }

    /**
     * @param  list<string>  $capabilities
     * @param  list<string>  $hooks
     */
    protected function manifest(array $capabilities, array $hooks = [], string $type = 'safe'): PluginManifest
    {
        $dir = storage_path('framework/testing/'.uniqid('sandbox_', true));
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
            'hooks' => $hooks,
        ], $dir, false);
    }
}
