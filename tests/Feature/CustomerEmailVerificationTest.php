<?php

namespace Tests\Feature;

use App\Domain\Customer\Models\Customer;
use App\Domain\Customer\Services\CustomerEmailVerification;
use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\PageDocument;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\Support\ModuleCustomersWrite;
use App\Domain\Settings\ShopSetting;
use App\Mail\ShopHtmlMail;
use App\Models\Admin;
use App\Support\Hooks\HookManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Tests\TestCase;

class CustomerEmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        ShopSetting::put('performance.api_cache', false);
        Cache::flush();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        HookManager::flush();
        parent::tearDown();
    }

    private function register(string $email = 'vera@example.com'): Customer
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Vera Verify',
            'email' => $email,
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ])->assertSuccessful();

        return Customer::query()->where('email', $email)->firstOrFail();
    }

    private function sentLink(string $email): string
    {
        $link = null;
        Mail::assertSent(ShopHtmlMail::class, function (ShopHtmlMail $mail) use ($email, &$link) {
            if (! $mail->hasTo($email) || ! preg_match('#https?://[^"\'\s<>]+/email/verify/\d+/\d+/[a-f0-9]{64}#', $mail->htmlBody, $m)) {
                return false;
            }
            $link = html_entity_decode($m[0]);

            return true;
        });

        return (string) parse_url((string) $link, PHP_URL_PATH);
    }

    public function test_required_verification_sends_a_link_that_unlocks_sign_in(): void
    {
        ShopSetting::put('customers.email_verification', 'required');
        $verified = [];
        HookManager::listen('action.customer.email.verified.after', function (array $payload) use (&$verified) {
            $verified[] = $payload;

            return $payload;
        });

        $customer = $this->register();
        $this->assertNull($customer->email_verified_at);
        $path = $this->sentLink('vera@example.com');

        $this->postJson('/api/v1/auth/login', ['email' => 'vera@example.com', 'password' => 'Password123'])
            ->assertStatus(403)
            ->assertJsonPath('message', 'Please verify your email before signing in.');

        $this->get($path)->assertRedirect('/login?verified=1');
        $this->assertNotNull($customer->fresh()->email_verified_at);
        $this->assertSame([['id' => $customer->id, 'email' => 'vera@example.com', 'source' => 'link']], $verified);

        $this->postJson('/api/v1/auth/login', ['email' => 'vera@example.com', 'password' => 'Password123'])->assertOk();
    }

    public function test_tampered_expired_and_stale_links_are_refused(): void
    {
        ShopSetting::put('customers.email_verification', 'required');
        $customer = $this->register();
        $path = $this->sentLink('vera@example.com');
        [, , , $id, $expires, $signature] = explode('/', $path);

        $this->get("/email/verify/{$id}/".($expires + 60)."/{$signature}")->assertRedirect('/login?verified=invalid');
        $this->get("/email/verify/".($id + 1)."/{$expires}/{$signature}")->assertRedirect('/login?verified=invalid');

        $this->travel(CustomerEmailVerification::LINK_HOURS + 1)->hours();
        $this->get($path)->assertRedirect('/login?verified=invalid');
        $this->travelBack();

        // Changing the email invalidates links sent to the old address.
        $customer->forceFill(['email' => 'new@example.com'])->save();
        $this->get($path)->assertRedirect('/login?verified=invalid');
        $this->assertNull($customer->fresh()->email_verified_at);
    }

    public function test_optional_verification_sends_no_link_on_sign_up(): void
    {
        ShopSetting::put('customers.email_verification', 'optional');
        $this->register();

        Mail::assertNotSent(ShopHtmlMail::class, fn (ShopHtmlMail $mail) => str_contains($mail->htmlBody, '/email/verify/'));
    }

    public function test_resend_is_silent_for_unknown_emails_and_rate_limited(): void
    {
        ShopSetting::put('customers.email_verification', 'required');
        $this->register();
        Mail::fake();

        $this->postJson('/api/v1/auth/verify-email/resend', ['email' => 'nobody@example.com'])->assertOk()->assertJsonPath('ok', true);
        Mail::assertNothingSent();

        for ($i = 0; $i < CustomerEmailVerification::RESEND_LIMIT + 1; $i++) {
            $this->postJson('/api/v1/auth/verify-email/resend', ['email' => 'VERA@example.com'])->assertOk();
        }
        Mail::assertSent(ShopHtmlMail::class, CustomerEmailVerification::RESEND_LIMIT);
    }

    public function test_admin_can_send_the_link_or_mark_the_email_verified(): void
    {
        $customer = Customer::factory()->create(['email_verified_at' => null]);
        $admin = Admin::query()->firstOrFail();

        $this->actingAs($admin, 'admin')->post('/admin/customers/'.$customer->id.'/verification-email')->assertRedirect();
        $this->assertNotSame('', $this->sentLink($customer->email));

        $this->actingAs($admin, 'admin')->post('/admin/customers/'.$customer->id.'/email-verified')->assertRedirect();
        $this->assertNotNull($customer->fresh()->email_verified_at);
    }

    public function test_extension_sdk_verification_calls_need_their_capabilities(): void
    {
        $customer = Customer::factory()->create(['email_verified_at' => null]);
        $writer = new ModuleCustomersWrite($this->manifest([Capabilities::CUSTOMERS_WRITE]));

        $this->assertFalse($writer->isEmailVerified($customer->id));
        $this->assertTrue($writer->sendVerificationEmail($customer->id));
        $writer->markEmailVerified($customer->id);
        $this->assertTrue($writer->isEmailVerified($customer->id));
        $this->assertFalse($writer->sendVerificationEmail($customer->id), 'Nothing to send once verified.');
        $this->assertTrue((bool) $customer->fresh()->is_enabled, 'Verification never touches is_enabled.');

        $reader = new ModuleCustomersWrite($this->manifest([Capabilities::CUSTOMERS_READ]));
        $this->assertTrue($reader->isEmailVerified($customer->id));
        $this->expectException(InvalidArgumentException::class);
        $reader->markEmailVerified($customer->id);
    }

    public function test_extension_buttons_may_post_only_to_their_own_pages(): void
    {
        $actions = [
            ['label' => 'Own page', 'post_url' => '/admin/modules/acme/verifier/resend', 'post_data' => ['mode' => 'soft']],
            ['label' => 'Disable an app', 'post_url' => '/admin/extensions/weblytic/wtsfraudguard/enable'],
            ['label' => 'Reset an app', 'post_url' => '/admin/extensions/weblytic/wtsstripe/reset'],
            ['label' => 'Other app', 'post_url' => '/admin/modules/weblytic/wtsloyalty/settings'],
            ['label' => 'Outside', 'post_url' => 'https://evil.example/admin/modules/acme/verifier/resend'],
        ];

        $this->assertSame([], PageDocument::listRowActions($actions), 'No POST buttons when the owner is unknown.');

        $owned = PageDocument::forOwner('acme/verifier', fn () => PageDocument::listRowActions($actions));
        $this->assertCount(1, $owned);
        $this->assertSame('/admin/modules/acme/verifier/resend', $owned[0]['post_url']);
        $this->assertSame(['mode' => 'soft'], $owned[0]['post_data']);
        $this->assertArrayNotHasKey('href', $owned[0]);

        $buttons = PageDocument::forOwner('acme/verifier', fn () => PageDocument::blocks([
            ['type' => 'button', 'label' => 'Own', 'post_url' => '/admin/modules/acme/verifier/resend'],
            ['type' => 'button', 'label' => 'Core', 'post_url' => '/admin/extensions/weblytic/wtsstripe/reset'],
        ]));
        $this->assertSame('/admin/modules/acme/verifier/resend', $buttons[0]['post_url'] ?? null);
        $this->assertArrayNotHasKey('post_url', $buttons[1] ?? []);

        // The core "Login as customer" action still works without an owner.
        $core = PageDocument::listRowActions([['label' => 'Login as', 'action' => 'customer.impersonate', 'customer_id' => 5]]);
        $this->assertSame('customer.impersonate', $core[0]['action'] ?? null);
    }

    /** @param  list<string>  $capabilities */
    private function manifest(array $capabilities): PluginManifest
    {
        return PluginManifest::fromArray([
            'vendor' => 'acme',
            'name' => 'verifier',
            'version' => '1.0.0',
            'capabilities' => $capabilities,
        ], sys_get_temp_dir());
    }
}
