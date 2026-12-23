<?php

namespace Tests\Feature;

use App\Domain\Api\Graphql\GraphqlShopResponseCache;
use App\Domain\Api\Graphql\IntegrationTokenAllowlist;
use App\Domain\Api\Models\OAuth2Client;
use App\Domain\Auth\Models\Role;
use App\Domain\Customer\Models\Customer;
use App\Domain\Marketing\Models\NewsletterSubscriber;
use App\Domain\Marketing\Support\NewsletterUnsubscribe;
use App\Domain\Settings\ShopSetting;
use App\Domain\Store\StoreContext;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LowSeverityApiHardeningTest extends TestCase
{
    use RefreshDatabase;

    // ---- L1a: public API response caches must split on currency ----

    #[Test]
    public function rest_storefront_cache_does_not_share_a_body_across_currencies(): void
    {
        $this->seed();
        ShopSetting::put('performance.api_cache', true);
        ShopSetting::put('performance.catalog_ttl', '600');
        Cache::flush();

        $usd = $this->withHeader('X-Wento-Currency', 'USD')->getJson('/api/v1/store')->assertOk();
        $this->assertSame('MISS', $usd->headers->get('X-Wento-Cache'));

        $eur = $this->withHeader('X-Wento-Currency', 'EUR')->getJson('/api/v1/store')->assertOk();
        $this->assertSame('MISS', $eur->headers->get('X-Wento-Cache'), 'EUR visitor was served the USD body.');

        $again = $this->withHeader('X-Wento-Currency', 'EUR')->getJson('/api/v1/store')->assertOk();
        $this->assertSame('HIT', $again->headers->get('X-Wento-Cache'));
        $this->assertStringContainsString('X-Wento-Currency', (string) $again->headers->get('Vary'));
    }

    #[Test]
    public function graphql_shop_cache_key_follows_the_resolved_currency(): void
    {
        $this->seed();
        $request = Request::create('/api/v1/graphql', 'POST');
        $request->setLaravelSession(app('session.store'));
        $query = '{ shop { name } }';

        app()->instance('wento.currency', 'USD');
        $usd = GraphqlShopResponseCache::key($request, $query, null, null);
        // Cookie / ?currency= choices only reach the app binding, not the header attribute.
        app()->instance('wento.currency', 'EUR');
        $eur = GraphqlShopResponseCache::key($request, $query, null, null);

        $this->assertNotSame($usd, $eur);
    }

    // ---- L1b: newsletter unsubscribe needs proof and answers the same either way ----

    #[Test]
    public function unsubscribe_without_token_cannot_opt_out_someone_else(): void
    {
        $this->seed();
        ShopSetting::put('api.require_storefront_key', false);
        NewsletterSubscriber::query()->create(['email' => 'victim@example.com', 'is_subscribed' => true]);

        $this->postJson('/api/v1/store/unsubscribe-newsletters', ['email' => 'victim@example.com'])
            ->assertForbidden();
        $this->deleteJson('/api/v1/store/newsletters', ['email' => 'victim@example.com', 'token' => 'nope'])
            ->assertForbidden();

        $this->assertTrue((bool) NewsletterSubscriber::query()->where('email', 'victim@example.com')->value('is_subscribed'));
    }

    #[Test]
    public function unsubscribe_with_token_gives_the_same_answer_for_listed_and_unlisted_addresses(): void
    {
        $this->seed();
        ShopSetting::put('api.require_storefront_key', false);
        NewsletterSubscriber::query()->create(['email' => 'listed@example.com', 'is_subscribed' => true]);

        $listed = $this->postJson('/api/v1/store/unsubscribe-newsletters', [
            'email' => 'listed@example.com',
            'token' => NewsletterUnsubscribe::token('listed@example.com'),
        ])->assertOk();
        $unlisted = $this->postJson('/api/v1/store/unsubscribe-newsletters', [
            'email' => 'unlisted@example.com',
            'token' => NewsletterUnsubscribe::token('unlisted@example.com'),
        ])->assertOk();
        $again = $this->postJson('/api/v1/store/unsubscribe-newsletters', [
            'email' => 'listed@example.com',
            'token' => NewsletterUnsubscribe::token('listed@example.com'),
        ])->assertOk();

        $this->assertSame($listed->json(), $unlisted->json());
        $this->assertSame($listed->json(), $again->json());
        $this->assertFalse((bool) NewsletterSubscriber::query()->where('email', 'listed@example.com')->value('is_subscribed'));
    }

    #[Test]
    public function signed_in_customer_can_unsubscribe_their_own_address(): void
    {
        $this->seed();
        ShopSetting::put('api.require_storefront_key', false);
        $customer = Customer::factory()->create([
            'store_id' => app(StoreContext::class)->requireId(),
            'email' => 'owner@example.com',
            'newsletter' => true,
        ]);
        NewsletterSubscriber::query()->create(['email' => 'owner@example.com', 'is_subscribed' => true]);

        $this->actingAs($customer, 'customer')
            ->postJson('/api/v1/store/unsubscribe-newsletters', [])
            ->assertOk();

        $this->assertFalse((bool) NewsletterSubscriber::query()->where('email', 'owner@example.com')->value('is_subscribed'));
        $this->assertFalse((bool) $customer->fresh()->newsletter);
    }

    #[Test]
    public function graphql_unsubscribe_requires_proof_too(): void
    {
        $this->seed();
        ShopSetting::put('api.require_storefront_key', false);
        NewsletterSubscriber::query()->create(['email' => 'gql-victim@example.com', 'is_subscribed' => true]);

        $res = $this->postJson('/api/v1/graphql', [
            'query' => 'mutation { unsubscribeNewsletter(email: "gql-victim@example.com") { ok message } }',
        ])->assertOk();
        $this->assertNotEmpty($res->json('errors'));
        $this->assertTrue((bool) NewsletterSubscriber::query()->where('email', 'gql-victim@example.com')->value('is_subscribed'));

        $token = NewsletterUnsubscribe::token('gql-victim@example.com');
        $ok = $this->postJson('/api/v1/graphql', [
            'query' => 'mutation { unsubscribeNewsletter(email: "gql-victim@example.com", token: "'.$token.'") { ok message } }',
        ])->assertOk();
        $this->assertSame(NewsletterUnsubscribe::MESSAGE, $ok->json('data.unsubscribeNewsletter.message'));
        $this->assertFalse((bool) NewsletterSubscriber::query()->where('email', 'gql-victim@example.com')->value('is_subscribed'));
    }

    #[Test]
    public function subscribe_does_not_reveal_an_existing_subscription(): void
    {
        $this->seed();
        ShopSetting::put('api.require_storefront_key', false);
        NewsletterSubscriber::query()->create(['email' => 'known@example.com', 'is_subscribed' => true]);

        $known = $this->postJson('/api/v1/store/newsletters', ['email' => 'known@example.com'])->assertOk();
        $fresh = $this->postJson('/api/v1/store/newsletters', ['email' => 'fresh@example.com'])->assertOk();

        $this->assertSame($known->json(), $fresh->json());
    }

    #[Test]
    public function newsletter_emails_carry_a_working_signed_unsubscribe_link(): void
    {
        $this->seed();
        $row = NewsletterSubscriber::query()->create(['email' => 'link@example.com', 'is_subscribed' => true]);

        $html = NewsletterUnsubscribe::decorate('<p>Hello</p>', $row);
        $url = NewsletterUnsubscribe::url($row);
        $this->assertStringContainsString(e($url), $html);

        $this->get($url)->assertOk()->assertSee('Unsubscribe');
        $this->assertTrue((bool) $row->fresh()->is_subscribed, 'GET must only show the confirm form.');

        $this->get(preg_replace('/signature=[^&]+/', 'signature=bad', $url))->assertForbidden();

        $path = parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
            ->post($path)
            ->assertOk();
        $this->assertFalse((bool) $row->fresh()->is_subscribed);
    }

    // ---- L3a: integration token IP allowlist has no implicit loopback ----

    #[Test]
    public function integration_allowlist_does_not_implicitly_allow_loopback(): void
    {
        $token = new PersonalAccessToken();
        $token->abilities = ['admin:graphql', 'ip:203.0.113.7'];

        $this->assertTrue(IntegrationTokenAllowlist::allows($token, '203.0.113.7'));
        $this->assertFalse(IntegrationTokenAllowlist::allows($token, '127.0.0.1'));
        $this->assertFalse(IntegrationTokenAllowlist::allows($token, '::1'));

        $token->abilities = ['admin:graphql', 'ip:127.0.0.1'];
        $this->assertTrue(IntegrationTokenAllowlist::allows($token, '127.0.0.1'));
    }

    // ---- L3b: SMS / OTP / registration do not reveal registered numbers or emails ----

    #[Test]
    public function sms_send_answers_the_same_for_known_and_unknown_emails(): void
    {
        $this->seed();
        ShopSetting::put('auth.sms_otp', true);
        Customer::factory()->create([
            'store_id' => app(StoreContext::class)->requireId(),
            'email' => 'sms-known@example.com',
            'phone' => '+15551219001',
        ]);

        $known = $this->postJson('/api/v1/auth/sms/send', ['email' => 'sms-known@example.com'])->assertOk()->json();
        $unknown = $this->postJson('/api/v1/auth/sms/send', ['email' => 'sms-nobody@example.com'])->assertOk()->json();

        // sandbox_code is only filled in local/testing; compare everything else.
        unset($known['sandbox_code'], $unknown['sandbox_code']);
        $this->assertSame($known, $unknown);
    }

    #[Test]
    public function otp_send_does_not_say_whether_a_number_is_registered(): void
    {
        $this->seed();
        ShopSetting::put('auth.login_mobile_password', true);
        ShopSetting::put('auth.login_mobile_otp', true);
        Customer::factory()->create([
            'store_id' => app(StoreContext::class)->requireId(),
            'phone' => '+19990009001',
        ]);

        $this->postJson('/api/v1/auth/otp/send', ['phone' => '+19990009002', 'purpose' => 'login'])
            ->assertOk()->assertJsonPath('ok', true);
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '+19990009001', 'purpose' => 'register'])
            ->assertOk()->assertJsonPath('ok', true);

        // Registering with a taken number but no proof only asks for the SMS proof.
        $res = $this->postJson('/api/v1/auth/register', [
            'first_name' => 'Probe',
            'last_name' => 'User',
            'email' => 'probe@example.com',
            'password' => 'Password1a',
            'password_confirmation' => 'Password1a',
            'phone' => '+19990009001',
            'phone_token' => 'bogus',
            'gdpr_agreed' => true,
        ])->assertStatus(422);
        $this->assertStringNotContainsString('already', strtolower(json_encode($res->json('errors.phone')) ?: ''));
        $this->assertStringNotContainsString('taken', strtolower(json_encode($res->json('errors.phone')) ?: ''));
    }

    #[Test]
    public function graphql_registration_is_rate_limited(): void
    {
        $this->seed();
        ShopSetting::put('api.require_storefront_key', false);
        Customer::factory()->create([
            'store_id' => app(StoreContext::class)->requireId(),
            'email' => 'taken@example.com',
        ]);

        $mutation = 'mutation { registerCustomer(email: "taken@example.com", firstName: "A", lastName: "B", password: "Password1a") { success } }';
        $last = null;
        for ($i = 0; $i < 6; $i++) {
            $last = $this->postJson('/api/v1/graphql', ['query' => $mutation])->assertOk();
        }
        $this->assertStringContainsString('Too many', (string) $last->json('errors.0.message'));
    }

    // ---- L6a: every admin CSV export neutralises formulas ----

    #[Test]
    public function admin_customer_export_neutralises_formula_cells(): void
    {
        $this->seed();
        $admin = Admin::query()->firstOrFail();
        Customer::factory()->create([
            'store_id' => app(StoreContext::class)->requireId(),
            'first_name' => '=HYPERLINK("http://evil.example","x")',
        ]);

        $csv = $this->actingAs($admin, 'admin')->get('/api/v1/console/customers/export')->assertOk()->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',"=HYPERLINK', $csv);
    }

    #[Test]
    public function no_csv_export_writes_raw_fputcsv_rows(): void
    {
        $offenders = [];
        foreach (array_merge(
            glob(base_path('app/Http/Controllers/Api/V1/Admin*Export*.php')) ?: [],
            [base_path('app/Http/Controllers/Admin/GdprRequestController.php')],
        ) as $file) {
            $src = (string) file_get_contents($file);
            if (preg_match('/(?<![:\w\\\\])fputcsv\s*\(/', $src)) {
                $offenders[] = basename($file);
            }
        }
        $seller = (string) file_get_contents(base_path('app/Http/Controllers/Admin/Multivendor/SellerProductController.php'));
        if (str_contains($seller, "implode(',', [")) {
            $offenders[] = 'SellerProductController.php';
        }

        $this->assertSame([], $offenders, 'CSV rows must go through CsvSafe.');
    }

    // ---- L6b: the last enabled super admin cannot be disabled or demoted ----

    private function twoSuperAdminsOneDisabled(): Admin
    {
        $this->seed();
        $actor = Admin::query()->firstOrFail();
        $actor->load('roles');
        $this->assertTrue($actor->isSuperAdmin());
        $dormant = Admin::factory()->create(['is_enabled' => false]);
        $dormant->grantSuperAdmin();

        return $actor;
    }

    #[Test]
    public function graphql_cannot_disable_the_last_enabled_super_admin(): void
    {
        $actor = $this->twoSuperAdminsOneDisabled();

        $res = $this->actingAs($actor, 'admin')->postJson('/api/v1/console/graphql', [
            'query' => 'mutation ($id: ID!) { updateAdminSettingsUser(id: $id, status: 0) { id status } }',
            'variables' => ['id' => (string) $actor->id],
        ])->assertOk();

        $this->assertNotEmpty($res->json('errors'));
        $this->assertTrue((bool) $actor->fresh()->is_enabled);
    }

    #[Test]
    public function rest_cannot_disable_or_demote_the_last_enabled_super_admin(): void
    {
        $actor = $this->twoSuperAdminsOneDisabled();
        $other = Role::query()->where('slug', '!=', 'super_admin')->first()
            ?? Role::query()->create(['name' => 'Desk', 'slug' => 'desk-l6b']);

        $this->actingAs($actor, 'admin')
            ->putJson('/api/v1/console/settings/users/'.$actor->id, ['status' => 0])
            ->assertStatus(422);
        $this->assertTrue((bool) $actor->fresh()->is_enabled);

        $this->actingAs($actor, 'admin')
            ->putJson('/api/v1/console/settings/users/'.$actor->id, ['roleId' => $other->id])
            ->assertStatus(422);
        $this->assertTrue($actor->fresh()->load('roles')->isSuperAdmin());
    }

    // ---- L6c: OAuth2 client_credentials ----

    private function oauthClient(bool $confidential, array $scopes): OAuth2Client
    {
        return OAuth2Client::query()->create([
            'name' => 'L6c',
            'client_id' => 'l6c-'.($confidential ? 'conf' : 'pub'),
            'client_secret_hash' => password_hash('s3cret', PASSWORD_DEFAULT),
            'scopes' => $scopes,
            'is_confidential' => $confidential,
            'is_enabled' => true,
        ]);
    }

    #[Test]
    public function public_clients_cannot_use_client_credentials(): void
    {
        $this->seed();
        $this->oauthClient(false, ['catalog.read']);

        $this->postJson('/api/v1/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => 'l6c-pub',
            'scope' => 'admin.everything',
        ])->assertStatus(400)->assertJsonPath('error', 'unauthorized_client');
    }

    #[Test]
    public function client_credentials_scopes_stay_within_the_client_allowlist(): void
    {
        $this->seed();
        $this->oauthClient(true, ['catalog.read']);

        $this->postJson('/api/v1/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => 'l6c-conf',
            'client_secret' => 's3cret',
            'scope' => 'catalog.read admin.everything',
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_scope');

        $ok = $this->postJson('/api/v1/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => 'l6c-conf',
            'client_secret' => 's3cret',
            'scope' => 'catalog.read',
        ])->assertOk();
        $this->assertNotEmpty($ok->json('access_token'));

        // A client with no allowed scopes is granted none, not whatever it asks for.
        $bare = OAuth2Client::query()->create([
            'name' => 'bare', 'client_id' => 'l6c-bare', 'client_secret_hash' => password_hash('s3cret', PASSWORD_DEFAULT),
            'scopes' => [], 'is_confidential' => true, 'is_enabled' => true,
        ]);
        $tokens = app(\App\Domain\Api\Services\OAuth2JwtService::class)->issueTokens($bare, 'client', null, ['admin.everything']);
        $claims = app(\App\Domain\Api\Services\OAuth2JwtService::class)->verifyAccessToken((string) ($tokens['access_token'] ?? ''));
        $this->assertSame('', (string) ($claims['scope'] ?? ''));
    }
}
