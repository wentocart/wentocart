<?php

namespace Tests\Feature;

use App\Domain\Api\Graphql\IntegrationTokenPermissions;
use App\Domain\Checkout\Models\Cart;
use App\Domain\Checkout\Services\CheckoutService;
use App\Domain\Customer\Models\Customer;
use App\Domain\Customer\ShopSessionGuard;
use App\Domain\Security\SessionRevoker;
use App\Domain\Security\Totp;
use App\Domain\Settings\ShopSetting;
use App\Domain\Store\StoreContext;
use App\Models\Admin;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * Regression tests for the "Accounts and sessions" audit findings (M1-M6).
 */
class AccountSessionSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    protected function customer(array $attrs = []): Customer
    {
        return Customer::factory()->create(array_merge([
            'store_id' => app(StoreContext::class)->requireId(),
        ], $attrs));
    }

    protected function bearerAccount(string $plain): \Illuminate\Testing\TestResponse
    {
        auth()->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$plain)->getJson('/api/v1/account');
    }

    // ---- M1: customer bearer tokens ----

    public function test_impersonation_token_stops_working_after_its_expiry(): void
    {
        $customer = $this->customer();
        $plain = $customer->createToken('admin-impersonation', ['*'], now()->addHour())->plainTextToken;

        $this->bearerAccount($plain)->assertOk();

        $this->travel(61)->minutes();
        $this->bearerAccount($plain)->assertUnauthorized();

        auth()->forgetGuards();
        $me = $this->withHeader('Authorization', 'Bearer '.$plain)
            ->postJson('/api/v1/graphql', ['query' => '{ me { id } }']);
        $this->assertNull($me->json('data.me'));
    }

    public function test_token_older_than_sanctum_expiration_is_rejected(): void
    {
        config(['sanctum.expiration' => 60]);
        $plain = $this->customer()->createToken('app')->plainTextToken;
        $this->bearerAccount($plain)->assertOk();

        $this->travel(2)->hours();
        $this->bearerAccount($plain)->assertUnauthorized();
    }

    public function test_disabled_customer_token_is_rejected(): void
    {
        $customer = $this->customer();
        $plain = $customer->createToken('app')->plainTextToken;
        $this->bearerAccount($plain)->assertOk();

        $customer->forceFill(['is_enabled' => false])->save();
        $this->bearerAccount($plain)->assertUnauthorized();

        auth()->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$plain)
            ->postJson('/api/v1/store/verify-tokens')
            ->assertJsonPath('isValid', false);
    }

    public function test_token_is_refused_on_a_shop_that_cannot_see_the_customer(): void
    {
        $customer = $this->customer(['store_id' => 999999]);
        $plain = $customer->createToken('app')->plainTextToken;

        $this->bearerAccount($plain)->assertUnauthorized();
    }

    public function test_password_change_revokes_other_tokens_but_keeps_the_current_one(): void
    {
        $customer = $this->customer();
        $current = $customer->createToken('phone')->plainTextToken;
        $other = $customer->createToken('laptop')->plainTextToken;
        $otherId = PersonalAccessToken::findToken($other)?->id;

        auth()->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$current)
            ->patchJson('/api/v1/account', [
                'name' => 'New Name',
                'email' => $customer->email,
                'first_name' => 'New',
                'last_name' => 'Name',
                'current_password' => 'password',
                'password' => 'NewPassw0rd',
                'password_confirmation' => 'NewPassw0rd',
            ])->assertOk();

        $this->assertNull(PersonalAccessToken::query()->find($otherId));
        $this->assertNotNull(PersonalAccessToken::findToken($current));
    }

    public function test_password_reset_revokes_every_token(): void
    {
        $customer = $this->customer();
        $customer->createToken('a');
        $customer->createToken('b');

        SessionRevoker::revokeOthers('customer', $customer->id);

        $this->assertSame(0, $customer->tokens()->count());
    }

    // ---- M2: session revocation and disabled accounts ----

    public function test_revoker_removes_encrypted_json_database_sessions(): void
    {
        config(['session.driver' => 'database', 'session.table' => 'sessions']);
        $key = 'login_customer_'.sha1(ShopSessionGuard::class);
        $store = fn (array $data, bool $encrypt) => base64_encode($encrypt ? encrypt(json_encode($data)) : json_encode($data));
        DB::table('sessions')->insert([
            ['id' => 'mine-enc', 'payload' => $store(['_token' => 'x', $key => 7], true), 'last_activity' => time()],
            ['id' => 'mine-plain', 'payload' => $store([$key => 7], false), 'last_activity' => time()],
            ['id' => 'other-user', 'payload' => $store([$key => 9], true), 'last_activity' => time()],
            ['id' => 'admin-same-id', 'payload' => $store(['login_admin_'.sha1(SessionGuard::class) => 7], true), 'last_activity' => time()],
        ]);

        SessionRevoker::revokeOthers('customer', 7);

        $this->assertSame(['admin-same-id', 'other-user'], DB::table('sessions')->orderBy('id')->pluck('id')->all());
    }

    public function test_revoker_removes_encrypted_json_file_sessions(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'wento-sessions-'.bin2hex(random_bytes(4));
        mkdir($dir);
        config(['session.driver' => 'file', 'session.files' => $dir]);
        $key = 'login_admin_'.sha1(SessionGuard::class);
        File::put($dir.'/mine', encrypt(json_encode([$key => 3])));
        File::put($dir.'/other', encrypt(json_encode([$key => 4])));

        try {
            SessionRevoker::revokeOthers('admin', 3);
            $this->assertFileDoesNotExist($dir.'/mine');
            $this->assertFileExists($dir.'/other');
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_disabled_admin_loses_an_open_session(): void
    {
        $admin = Admin::factory()->create();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect();
        auth()->forgetGuards();
        $this->get('/admin/account')->assertOk();

        $admin->forceFill(['is_enabled' => false])->save();
        auth()->forgetGuards();
        $this->get('/admin/account')->assertRedirect();
        $this->assertNull(auth('admin')->user());
    }

    public function test_disabled_customer_loses_an_open_session(): void
    {
        $customer = $this->customer();
        $this->postJson('/api/v1/auth/login', ['email' => $customer->email, 'password' => 'password'])->assertOk();
        auth()->forgetGuards();
        $this->getJson('/api/v1/auth/me')->assertJsonPath('customer.email', $customer->email);

        $customer->forceFill(['is_enabled' => false])->save();
        auth()->forgetGuards();
        $this->getJson('/api/v1/auth/me')->assertJsonPath('customer', null);
    }

    // ---- M3: SMS login ----

    public function test_sms_login_still_requires_totp(): void
    {
        ShopSetting::put('auth.sms_otp', true);
        $customer = $this->customer(['phone' => '+15551212001']);
        $customer->forceFill(['totp_secret' => Totp::secret(), 'totp_confirmed_at' => now()])->save();

        $code = $this->postJson('/api/v1/auth/sms/send', ['email' => $customer->email])->json('sandbox_code');
        $this->assertNotEmpty($code);

        $this->postJson('/api/v1/auth/sms', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('mfa_required', true)
            ->assertJsonPath('customer', null);
        $this->assertNull(auth('customer')->user());
    }

    public function test_sms_login_respects_required_email_verification(): void
    {
        ShopSetting::put('auth.sms_otp', true);
        ShopSetting::put('customers.email_verification', 'required');
        $customer = $this->customer(['phone' => '+15551212002', 'email_verified_at' => null]);

        $code = $this->postJson('/api/v1/auth/sms/send', ['email' => $customer->email])->json('sandbox_code');
        $this->postJson('/api/v1/auth/sms', ['code' => $code])->assertForbidden();
        $this->assertNull(auth('customer')->user());
    }

    // ---- M4: REST registration and checkout accounts ----

    protected function restRegister(string $email): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/store/customers', [
            'firstName' => 'Rest',
            'lastName' => 'Shopper',
            'email' => $email,
            'password' => 'Passw0rdOk',
            'confirmPassword' => 'Passw0rdOk',
        ]);
    }

    public function test_rest_register_waits_for_admin_approval(): void
    {
        ShopSetting::put('customers.account_activation', 'admin_approval');

        $this->restRegister('approve@example.test')->assertCreated()->assertJsonPath('token', null);

        $customer = Customer::query()->where('email', 'approve@example.test')->firstOrFail();
        $this->assertFalse((bool) $customer->is_enabled);
        $this->assertSame(0, $customer->tokens()->count());
    }

    public function test_rest_register_does_not_mark_email_verified(): void
    {
        ShopSetting::put('customers.email_verification', 'required');

        $this->restRegister('verify@example.test')->assertCreated()->assertJsonPath('token', null);
        $this->assertNull(Customer::query()->where('email', 'verify@example.test')->value('email_verified_at'));

        ShopSetting::put('customers.email_verification', 'optional');
        $this->restRegister('optional@example.test')->assertCreated();
        $this->assertNull(Customer::query()->where('email', 'optional@example.test')->value('email_verified_at'));
    }

    public function test_rest_register_is_refused_when_registration_is_off(): void
    {
        ShopSetting::put('customers.registration_enabled', false);

        $this->restRegister('closed@example.test')->assertForbidden();
    }

    public function test_checkout_created_account_is_not_marked_verified(): void
    {
        $cart = new Cart;
        $cart->store_id = app(StoreContext::class)->requireId();
        $method = new \ReflectionMethod(CheckoutService::class, 'openCheckoutAccount');

        $customer = $method->invoke(app(CheckoutService::class), $cart, [
            'email' => 'checkout@example.test',
            'password' => 'Passw0rdOk',
            'first_name' => 'Check',
            'last_name' => 'Out',
        ]);

        $this->assertNull($customer->fresh()->email_verified_at);
    }

    // ---- M5: web social login ----

    protected function enableFacebook(): void
    {
        ShopSetting::put('customers.social.facebook.enabled', true);
        ShopSetting::put('customers.social.facebook.client_id', 'fb-client');
        \App\Domain\Auth\SocialLogin::putSecret('facebook', 'fb-secret');
    }

    protected function socialCallback(string $provider): \Illuminate\Testing\TestResponse
    {
        $location = (string) $this->get('/auth/'.$provider.'/redirect')->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['state'] ?? null);

        return $this->get('/auth/'.$provider.'/callback?code=abc&state='.urlencode((string) $query['state']));
    }

    public function test_facebook_web_login_does_not_link_an_existing_account_by_email(): void
    {
        $this->enableFacebook();
        $victim = $this->customer(['email' => 'victim@example.test']);
        Http::fake([
            'graph.facebook.com/v21.0/oauth/access_token*' => Http::response(['access_token' => 'fb-access']),
            'graph.facebook.com/me*' => Http::response(['id' => 'fb-123', 'email' => 'victim@example.test', 'first_name' => 'A', 'last_name' => 'B']),
        ]);

        $this->socialCallback('facebook')
            ->assertRedirect(url('/login?social=exists'));

        $this->assertNull($victim->fresh()->facebook_id);
        $this->assertNull(auth('customer')->user());
    }

    public function test_facebook_web_login_creates_an_unverified_new_account(): void
    {
        $this->enableFacebook();
        Http::fake([
            'graph.facebook.com/v21.0/oauth/access_token*' => Http::response(['access_token' => 'fb-access']),
            'graph.facebook.com/me*' => Http::response(['id' => 'fb-456', 'email' => 'newfb@example.test', 'first_name' => 'N', 'last_name' => 'F']),
        ]);

        $this->socialCallback('facebook')
            ->assertRedirect(url('/account'));

        $created = Customer::query()->where('email', 'newfb@example.test')->firstOrFail();
        $this->assertSame('fb-456', $created->facebook_id);
        $this->assertNull($created->email_verified_at);
    }

    public function test_google_web_login_with_unverified_email_is_denied(): void
    {
        ShopSetting::put('customers.social.google.enabled', true);
        ShopSetting::put('customers.social.google.client_id', 'g-client');
        \App\Domain\Auth\SocialLogin::putSecret('google', 'g-secret');
        $victim = $this->customer(['email' => 'gvictim@example.test']);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'g-access']),
            'openidconnect.googleapis.com/*' => Http::response(['sub' => 'g-1', 'email' => 'gvictim@example.test', 'email_verified' => false]),
        ]);

        $this->socialCallback('google')
            ->assertRedirect(url('/login?social=denied'));
        $this->assertNull($victim->fresh()->google_id);
    }

    // ---- M6: console account update ----

    protected function consoleToken(Admin $admin, string $name = 'compat-admin-login'): string
    {
        return $admin->createToken($name, IntegrationTokenPermissions::merge(['admin:graphql', 'role:admin'], 'same'))->plainTextToken;
    }

    public function test_console_update_needs_current_password_for_email_and_password(): void
    {
        $admin = Admin::factory()->create(['email' => 'staff@example.test']);
        $plain = $this->consoleToken($admin);

        $this->withHeader('Authorization', 'Bearer '.$plain)
            ->putJson('/api/v1/console/update', ['email' => 'attacker@example.test'])
            ->assertStatus(422);
        auth()->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$plain)
            ->putJson('/api/v1/console/update', ['password' => 'Takeover123'])
            ->assertStatus(422);

        $admin->refresh();
        $this->assertSame('staff@example.test', $admin->email);
        $this->assertTrue(Hash::check('password', $admin->password));
    }

    public function test_console_password_change_revokes_other_login_tokens(): void
    {
        $admin = Admin::factory()->create();
        $current = $this->consoleToken($admin);
        $otherId = PersonalAccessToken::findToken($this->consoleToken($admin, 'other-device'))?->id;
        $integrationId = $admin->createToken('erp', IntegrationTokenPermissions::merge(['admin:graphql'], 'same'))->accessToken->id;

        $this->withHeader('Authorization', 'Bearer '.$current)
            ->putJson('/api/v1/console/update', ['current_password' => 'password', 'password' => 'Rotated123'])
            ->assertOk();

        $this->assertTrue(Hash::check('Rotated123', $admin->fresh()->password));
        $this->assertNull(PersonalAccessToken::query()->find($otherId));
        $this->assertNotNull(PersonalAccessToken::findToken($current));
        $this->assertNotNull(PersonalAccessToken::query()->find($integrationId));
    }
}
