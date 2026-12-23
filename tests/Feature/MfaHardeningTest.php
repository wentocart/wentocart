<?php

namespace Tests\Feature;

use App\Domain\Auth\SocialLogin;
use App\Domain\Customer\Models\Customer;
use App\Domain\Security\Totp;
use App\Domain\Security\TotpGuard;
use App\Domain\Security\WebAuthn;
use App\Domain\Settings\ShopSetting;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Security: TOTP replay, per-account 2FA limits, enroll secret re-reveal and
 * WebAuthn origin / rpIdHash / UP / signCount checks.
 */
class MfaHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function step(): int
    {
        return intdiv(time(), 30);
    }

    private function adminWithTotp(): Admin
    {
        $admin = Admin::query()->firstOrFail();
        $admin->forceFill([
            'password' => Hash::make('AdminPass1!'),
            'totp_secret' => Totp::secret(),
            'totp_confirmed_at' => now(),
            'totp_last_step' => null,
        ])->save();

        return $admin->fresh();
    }

    private function customerWithTotp(string $email = 'mfa@example.test'): Customer
    {
        $customer = Customer::factory()->create([
            'email' => $email,
            'password' => Hash::make('CustomerPass1!'),
            'is_enabled' => true,
            'email_verified_at' => now(),
        ]);
        $customer->forceFill(['totp_secret' => Totp::secret(), 'totp_confirmed_at' => now()])->save();

        return $customer->fresh();
    }

    /** Password step of the admin web login; leaves an MFA-pending session. */
    private function adminPasswordStep(Admin $admin, string $password = 'AdminPass1!'): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => $password])
            ->assertRedirect('/admin/mfa/challenge');
    }

    /** Password step of the customer REST login; leaves an MFA-pending session. */
    private function customerPasswordStep(Customer $customer, array $server = []): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->withServerVariables($server)
            ->postJson('/api/v1/auth/login', ['email' => $customer->email, 'password' => 'CustomerPass1!'])
            ->assertOk()
            ->assertJsonPath('mfa_required', true);
    }

    private function code(Admin|Customer $account, int $offset = 0): string
    {
        return Totp::at((string) $account->totp_secret, $this->step() + $offset);
    }

    // ---- 1. Replay -------------------------------------------------------

    #[Test]
    public function admin_web_totp_code_cannot_be_replayed(): void
    {
        $this->seed();
        $admin = $this->adminWithTotp();
        $code = $this->code($admin);

        $this->adminPasswordStep($admin);
        $this->post('/admin/mfa/challenge', ['code' => $code])->assertRedirect('/admin/dashboards');
        $this->assertAuthenticatedAs($admin, 'admin');
        $this->post('/admin/logout');

        $this->adminPasswordStep($admin);
        $this->post('/admin/mfa/challenge', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest('admin');
    }

    #[Test]
    public function customer_totp_code_cannot_be_replayed(): void
    {
        $this->seed();
        $customer = $this->customerWithTotp();
        $code = $this->code($customer);

        $this->customerPasswordStep($customer);
        $this->postJson('/api/v1/auth/mfa', ['code' => $code])->assertOk();

        $this->customerPasswordStep($customer);
        $this->postJson('/api/v1/auth/mfa', ['code' => $code])->assertStatus(422);
        $this->assertGuest('customer');
    }

    #[Test]
    public function console_login_totp_code_cannot_be_replayed(): void
    {
        $this->seed();
        $admin = $this->adminWithTotp();
        $code = $this->code($admin);
        $body = ['email' => $admin->email, 'password' => 'AdminPass1!', 'otp' => $code];

        $this->postJson('/api/v1/console/login', $body)->assertOk()->assertJsonStructure(['token']);
        $this->postJson('/api/v1/console/login', $body)
            ->assertStatus(401)
            ->assertJsonPath('error', 'mfa_invalid')
            ->assertJsonMissingPath('token');
        $this->assertSame(1, $admin->tokens()->count());
    }

    #[Test]
    public function graphql_social_login_otp_cannot_be_replayed(): void
    {
        $this->seed();
        ShopSetting::put('customers.social.google.enabled', true);
        ShopSetting::put('customers.social.google.client_id', 'our-client.apps.googleusercontent.com');
        SocialLogin::putSecret('google', 'our-secret');
        $customer = $this->customerWithTotp('social@example.test');
        Http::fake([
            'oauth2.googleapis.com/tokeninfo*' => Http::response(['aud' => 'our-client.apps.googleusercontent.com', 'azp' => 'our-client.apps.googleusercontent.com']),
            'openidconnect.googleapis.com/*' => Http::response(['sub' => 'g-9', 'email' => 'social@example.test', 'email_verified' => true]),
        ]);
        $code = $this->code($customer);
        $query = ['query' => 'mutation { createSocialLogin(provider: "google", accessToken: "tok", otp: "'.$code.'") { success code token } }'];

        $first = $this->postJson('/api/v1/graphql', $query);
        $this->assertTrue((bool) $first->json('data.createSocialLogin.success'), (string) $first->getContent());

        $this->app['auth']->forgetGuards();
        $second = $this->postJson('/api/v1/graphql', $query);
        $this->assertFalse((bool) $second->json('data.createSocialLogin.success'), (string) $second->getContent());
        $this->assertSame('MFA_REQUIRED', $second->json('data.createSocialLogin.code'));
        $this->assertNull($second->json('data.createSocialLogin.token'));
    }

    #[Test]
    public function an_older_code_is_refused_once_a_newer_one_was_used(): void
    {
        $this->seed();
        $customer = $this->customerWithTotp();

        $this->assertSame(TotpGuard::OK, TotpGuard::attempt($customer, $this->code($customer)));
        $this->assertSame(TotpGuard::INVALID, TotpGuard::attempt($customer->fresh(), $this->code($customer, -1)));
        $this->assertSame($this->step(), (int) $customer->fresh()->totp_last_step);
    }

    #[Test]
    public function a_step_consumed_by_a_parallel_request_is_refused_even_for_a_stale_model(): void
    {
        $this->seed();
        $customer = $this->customerWithTotp();
        $stale = Customer::query()->findOrFail($customer->id);
        $code = $this->code($customer);

        // Request A wins and records the step after request B already loaded the row.
        $this->assertSame(TotpGuard::OK, TotpGuard::attempt($customer, $code));
        $this->assertNull($stale->totp_last_step);
        $this->assertSame(TotpGuard::INVALID, TotpGuard::attempt($stale, $code));
    }

    // ---- 2. Per-account limits --------------------------------------------

    #[Test]
    public function customer_mfa_is_limited_per_account_across_ips(): void
    {
        $this->seed();
        $customer = $this->customerWithTotp();
        $valid = [$this->code($customer, -1), $this->code($customer), $this->code($customer, 1)];
        $wrong = collect(['000000', '111111', '222222', '333333'])->first(fn ($c) => ! in_array($c, $valid, true));

        for ($i = 1; $i <= TotpGuard::SHORT_MAX; $i++) {
            $ip = ['REMOTE_ADDR' => '10.0.0.'.$i];
            $this->customerPasswordStep($customer, $ip);
            $this->withServerVariables($ip)->postJson('/api/v1/auth/mfa', ['code' => $wrong])->assertStatus(422);
        }

        // Fresh IP, correct code: still refused while the account is locked.
        $ip = ['REMOTE_ADDR' => '10.0.1.1'];
        $this->customerPasswordStep($customer, $ip);
        $this->withServerVariables($ip)->postJson('/api/v1/auth/mfa', ['code' => $this->code($customer)])
            ->assertStatus(429);
        $this->assertGuest('customer');
        $this->assertNull($customer->fresh()->totp_last_step);

        $this->travel(61)->seconds();
        $ip = ['REMOTE_ADDR' => '10.0.1.2'];
        $this->customerPasswordStep($customer, $ip);
        $this->withServerVariables($ip)->postJson('/api/v1/auth/mfa', ['code' => $this->code($customer)])
            ->assertOk();
    }

    #[Test]
    public function many_failures_trigger_a_longer_lockout(): void
    {
        $this->seed();
        $admin = $this->adminWithTotp();

        for ($round = 0; $round < TotpGuard::LONG_MAX / TotpGuard::SHORT_MAX; $round++) {
            for ($i = 0; $i < TotpGuard::SHORT_MAX; $i++) {
                $this->assertNotSame(TotpGuard::OK, TotpGuard::attempt($admin, 'abcdef'));
            }
            $this->travel(61)->seconds();
        }

        $this->assertSame(TotpGuard::LOCKED, TotpGuard::attempt($admin, $this->code($admin)));
        $this->travel(TotpGuard::LONG_DECAY)->seconds();
        $this->assertSame(TotpGuard::OK, TotpGuard::attempt($admin, $this->code($admin)));
    }

    // ---- 3. Enroll must not re-reveal a confirmed secret ---------------------

    #[Test]
    public function customer_enroll_does_not_reveal_a_confirmed_secret(): void
    {
        $this->seed();
        $customer = $this->customerWithTotp();
        $secret = (string) $customer->totp_secret;

        $res = $this->actingAs($customer, 'customer')->postJson('/api/v1/auth/mfa/enroll');
        $res->assertStatus(409);
        $this->assertStringNotContainsString($secret, (string) $res->getContent());
        $this->assertSame($secret, (string) $customer->fresh()->totp_secret);
    }

    #[Test]
    public function customer_can_enroll_again_after_disabling_with_a_code(): void
    {
        $this->seed();
        $customer = $this->customerWithTotp();
        $old = (string) $customer->totp_secret;

        $this->actingAs($customer, 'customer')
            ->postJson('/api/v1/auth/mfa/disable', ['code' => $this->code($customer)])
            ->assertOk();
        $new = (string) $this->actingAs($customer->fresh(), 'customer')
            ->postJson('/api/v1/auth/mfa/enroll')
            ->assertOk()
            ->json('secret');

        $this->assertNotSame('', $new);
        $this->assertNotSame($old, $new);
        $this->assertNull($customer->fresh()->totp_confirmed_at);
    }

    #[Test]
    public function admin_enroll_does_not_reveal_a_confirmed_secret(): void
    {
        $this->seed();
        ShopSetting::put('privacy.admin_mfa', true);
        $admin = $this->adminWithTotp();
        $secret = (string) $admin->totp_secret;

        $res = $this->actingAs($admin, 'admin')->get('/admin/mfa/enroll');
        $res->assertOk()->assertInertia(fn ($page) => $page
            ->component('Auth/MfaEnroll')
            ->where('secret', null)
            ->where('otpauth', null)
            ->where('totp_confirmed', true));
        $this->assertStringNotContainsString($secret, (string) $res->getContent());
    }

    #[Test]
    public function admin_enroll_still_shows_a_pending_secret(): void
    {
        $this->seed();
        $admin = Admin::query()->firstOrFail();
        $admin->forceFill(['totp_secret' => null, 'totp_confirmed_at' => null])->save();

        $this->actingAs($admin, 'admin')->get('/admin/mfa/enroll')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Auth/MfaEnroll')
                ->where('secret', (string) $admin->fresh()->totp_secret)
                ->where('totp_confirmed', false));
    }

    // ---- 4. WebAuthn ----------------------------------------------------------

    /** @return array{0: \OpenSSLAsymmetricKey, 1: string} */
    private function p256(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->assertNotFalse($key);

        return [$key, (string) openssl_pkey_get_details($key)['key']];
    }

    private function b64u(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /**
     * @param  array<string, mixed>  $client
     * @return array<string, string>
     */
    private function assertion(\OpenSSLAsymmetricKey $key, string $credentialId, string $challenge, array $client = [], array $auth = []): array
    {
        $clientJson = (string) json_encode(array_merge([
            'type' => 'webauthn.get',
            'challenge' => $challenge,
            'origin' => 'http://localhost',
            'crossOrigin' => false,
        ], $client), JSON_UNESCAPED_SLASHES);
        $authData = ($auth['rpIdHash'] ?? hash('sha256', 'localhost', true))
            .chr($auth['flags'] ?? 0x05)
            .pack('N', $auth['count'] ?? 1);
        openssl_sign($authData.hash('sha256', $clientJson, true), $sig, $key, OPENSSL_ALGO_SHA256);

        return [
            'credential_id' => $credentialId,
            'client_data_json' => $this->b64u($clientJson),
            'authenticator_data' => $this->b64u($authData),
            'signature' => $this->b64u((string) $sig),
        ];
    }

    /** @return array{0: Admin, 1: \OpenSSLAsymmetricKey, 2: string} */
    private function adminWithPasskey(int $signCount = 0): array
    {
        $admin = Admin::query()->firstOrFail();
        [$key, $pem] = $this->p256();
        $id = $this->b64u(random_bytes(16));
        $admin->webauthnCredentials()->create([
            'credential_id' => $id,
            'public_key' => $pem,
            'sign_count' => $signCount,
            'name' => 'Test key',
        ]);

        return [$admin, $key, $id];
    }

    /**
     * @param  array<string, mixed>  $client
     * @param  array<string, mixed>  $auth
     */
    private function tryAssert(Admin $admin, \OpenSSLAsymmetricKey $key, string $id, array $client = [], array $auth = [], ?WebAuthn $webauthn = null): bool
    {
        $webauthn ??= app(WebAuthn::class);
        $challenge = (string) $webauthn->assertionOptions($admin)['challenge'];
        try {
            $webauthn->assert($admin, $this->assertion($key, $id, $challenge, $client, $auth));

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    #[Test]
    public function a_valid_passkey_assertion_signs_the_admin_in(): void
    {
        $this->seed();
        [$admin, $key, $id] = $this->adminWithPasskey();

        $this->adminPasswordStep($admin, 'password');
        $challenge = (string) $this->getJson('/admin/mfa/passkey/options')->assertOk()->json('challenge');
        $this->postJson('/admin/mfa/passkey/assert', $this->assertion($key, $id, $challenge))
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertAuthenticatedAs($admin, 'admin');
    }

    #[Test]
    public function passkey_assertion_from_another_origin_is_rejected(): void
    {
        $this->seed();
        [$admin, $key, $id] = $this->adminWithPasskey();

        $this->adminPasswordStep($admin, 'password');
        $challenge = (string) $this->getJson('/admin/mfa/passkey/options')->assertOk()->json('challenge');
        $this->postJson('/admin/mfa/passkey/assert', $this->assertion($key, $id, $challenge, ['origin' => 'https://evil.example']))
            ->assertStatus(422);
        $this->assertGuest('admin');

        $this->assertFalse($this->tryAssert($admin, $key, $id, ['origin' => 'http://localhost.evil.example']));
        $this->assertFalse($this->tryAssert($admin, $key, $id, ['crossOrigin' => true]));
        $this->assertTrue($this->tryAssert($admin, $key, $id, [], ['count' => 2]));
    }

    #[Test]
    public function passkey_assertion_for_another_rp_id_is_rejected(): void
    {
        $this->seed();
        [$admin, $key, $id] = $this->adminWithPasskey();

        $this->assertFalse($this->tryAssert($admin, $key, $id, [], ['rpIdHash' => hash('sha256', 'evil.example', true)]));
    }

    #[Test]
    public function passkey_assertion_without_user_presence_is_rejected(): void
    {
        $this->seed();
        [$admin, $key, $id] = $this->adminWithPasskey();

        $this->assertFalse($this->tryAssert($admin, $key, $id, [], ['flags' => 0x04]));
        $this->assertTrue($this->tryAssert($admin, $key, $id, [], ['flags' => 0x01]));
    }

    #[Test]
    public function user_verification_is_enforced_when_the_flow_requires_it(): void
    {
        $this->seed();
        [$admin, $key, $id] = $this->adminWithPasskey();
        $strict = new class extends WebAuthn
        {
            protected string $userVerification = 'required';
        };

        $this->assertFalse($this->tryAssert($admin, $key, $id, [], ['flags' => 0x01, 'count' => 1], $strict));
        $this->assertTrue($this->tryAssert($admin, $key, $id, [], ['flags' => 0x05, 'count' => 2], $strict));
    }

    #[Test]
    public function passkey_sign_count_must_increase(): void
    {
        $this->seed();
        [$admin, $key, $id] = $this->adminWithPasskey(5);

        $this->assertFalse($this->tryAssert($admin, $key, $id, [], ['count' => 5]));
        $this->assertFalse($this->tryAssert($admin, $key, $id, [], ['count' => 4]));
        $this->assertFalse($this->tryAssert($admin, $key, $id, [], ['count' => 0]));
        $this->assertTrue($this->tryAssert($admin, $key, $id, [], ['count' => 6]));
        $this->assertSame(6, (int) DB::table('webauthn_credentials')->where('credential_id', $id)->value('sign_count'));
        $this->assertFalse($this->tryAssert($admin, $key, $id, [], ['count' => 6]));
    }

    #[Test]
    public function authenticators_without_a_counter_keep_working(): void
    {
        $this->seed();
        [$admin, $key, $id] = $this->adminWithPasskey(0);

        $this->assertTrue($this->tryAssert($admin, $key, $id, [], ['count' => 0]));
        $this->assertTrue($this->tryAssert($admin, $key, $id, [], ['count' => 0]));
    }

    #[Test]
    public function passkey_client_data_type_and_challenge_are_checked(): void
    {
        $this->seed();
        [$admin, $key, $id] = $this->adminWithPasskey();

        $this->assertFalse($this->tryAssert($admin, $key, $id, ['type' => 'webauthn.create']));
        $this->assertFalse($this->tryAssert($admin, $key, $id, ['challenge' => $this->b64u(random_bytes(32))]));
    }

    #[Test]
    public function passkey_registration_checks_origin_rp_id_and_user_presence(): void
    {
        $this->seed();
        $admin = Admin::query()->firstOrFail();
        [$key] = $this->p256();
        $ec = openssl_pkey_get_details($key)['ec'];
        // COSE_Key {1: 2, 3: -7, -1: 1, -2: x, -3: y} and a CBOR "none" attestation object.
        $cose = "\xA5\x01\x02\x03\x26\x20\x01\x21\x58\x20".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)
            ."\x22\x58\x20".str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $register = function (array $client = [], array $auth = []) use ($admin, $cose): int {
            $this->actingAs($admin, 'admin');
            $challenge = (string) $this->getJson('/admin/mfa/passkey/register-options')->assertOk()->json('challenge');
            $clientJson = (string) json_encode(array_merge([
                'type' => 'webauthn.create',
                'challenge' => $challenge,
                'origin' => 'http://localhost',
            ], $client), JSON_UNESCAPED_SLASHES);
            $credId = random_bytes(16);
            $authData = ($auth['rpIdHash'] ?? hash('sha256', 'localhost', true)).chr($auth['flags'] ?? 0x45).pack('N', 0)
                .str_repeat("\0", 16).pack('n', 16).$credId.$cose;
            $object = "\xA3\x63fmt\x64none\x67attStmt\xA0\x68authData\x58".chr(strlen($authData)).$authData;

            return $this->postJson('/admin/mfa/passkey/register', [
                'credential_id' => $this->b64u($credId),
                'client_data_json' => $this->b64u($clientJson),
                'attestation_object' => $this->b64u($object),
            ])->status();
        };

        $this->assertSame(422, $register(['origin' => 'https://evil.example']));
        $this->assertSame(422, $register([], ['rpIdHash' => hash('sha256', 'evil.example', true)]));
        $this->assertSame(422, $register([], ['flags' => 0x40]));
        $this->assertSame(0, $admin->webauthnCredentials()->count());
        $this->assertSame(302, $register());
        $this->assertSame(1, $admin->webauthnCredentials()->count());
    }
}
