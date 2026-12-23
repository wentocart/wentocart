<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\GiftCard;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Services\GiftCardService;
use App\Domain\Customer\Models\Customer;
use App\Domain\Promo\DiscountContext;
use App\Domain\Promo\DiscountEngine;
use App\Domain\Promo\Models\DiscountRule;
use App\Domain\Auth\SocialLogin;
use App\Domain\Settings\ShopSetting;
use App\Http\Middleware\EnsureStorefrontApiStateful;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Security regressions for storefront audit findings (H3 seller discounts, and the
 * storefront H1/H4/H5/H6 fixes added below).
 */
class StorefrontHighSeverityGuardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_percent_discount_never_exceeds_its_base(): void
    {
        $rule = new DiscountRule(['action' => 'percent', 'value' => 1000]);
        $this->assertEqualsWithDelta(50.0, $rule->reductionFor(50.0), 0.001);

        $amount = new DiscountRule(['action' => 'amount', 'value' => 80]);
        $this->assertEqualsWithDelta(30.0, $amount->reductionFor(30.0), 0.001);
    }

    public function test_seller_deal_only_discounts_that_sellers_lines(): void
    {
        $this->seed();
        $rule = DiscountRule::query()->create([
            'name' => 'Seller deal',
            'apply_as' => 'cart',
            'action' => 'percent',
            'value' => 10,
            'is_enabled' => true,
        ]);
        $rule->forceFill(['seller_id' => 7])->save();

        $platform = (new Product)->forceFill(['id' => 1001, 'price' => 100, 'seller_id' => null]);
        $mine = (new Product)->forceFill(['id' => 1002, 'price' => 50, 'seller_id' => 7]);
        $other = (new Product)->forceFill(['id' => 1003, 'price' => 70, 'seller_id' => 9]);
        $lines = [
            ['product' => $platform, 'qty' => 1, 'line_total' => 100.0],
            ['product' => $mine, 'qty' => 1, 'line_total' => 50.0],
            ['product' => $other, 'qty' => 1, 'line_total' => 70.0],
        ];

        $keys = app(DiscountEngine::class)->eligibleLineKeys($rule->fresh(), DiscountContext::current(), $lines);
        $this->assertSame([1], $keys);
    }

    private function customer(string $email = 'owner@example.test'): Customer
    {
        return Customer::query()->forceCreate([
            'name' => 'Owner Person',
            'first_name' => 'Owner',
            'last_name' => 'Person',
            'email' => $email,
            'password' => Hash::make('OwnerPass123'),
            'is_enabled' => true,
        ]);
    }

    public function test_changing_email_needs_the_current_password(): void
    {
        $this->seed();
        $customer = $this->customer();
        $this->actingAs($customer, 'customer');
        $base = ['name' => 'Owner Person', 'first_name' => 'Owner', 'last_name' => 'Person'];

        $this->patchJson('/api/v1/account', $base + ['email' => 'attacker@example.test'])
            ->assertStatus(422);
        $this->assertSame('owner@example.test', $customer->fresh()->email);

        $this->patchJson('/api/v1/account', $base + ['email' => 'new@example.test', 'current_password' => 'OwnerPass123'])
            ->assertOk();
        $this->assertSame('new@example.test', $customer->fresh()->email);
    }

    public function test_graphql_email_change_needs_the_current_password(): void
    {
        $this->seed();
        $customer = $this->customer();
        $token = $customer->createToken('t')->plainTextToken;

        $res = $this->withToken($token)->postJson('/api/v1/graphql', [
            'query' => 'mutation { createCustomerProfileUpdate(email: "attacker@example.test") { customerProfileUpdate { email } } }',
        ]);
        $this->assertNotEmpty($res->json('errors'), (string) $res->getContent());
        $this->assertSame('owner@example.test', $customer->fresh()->email);
    }

    public function test_graphql_mutations_are_refused_over_get(): void
    {
        $this->seed();
        $this->get('/api/v1/graphql?query='.rawurlencode('mutation { createCustomerProfileUpdate(firstName: "x") { customerProfileUpdate { firstName } } }'))
            ->assertStatus(405);
        $this->get('/api/v1/graphql?query='.rawurlencode('{ __typename }'))->assertOk();
    }

    public function test_cross_site_requests_are_not_promoted_to_first_party(): void
    {
        $middleware = new EnsureStorefrontApiStateful;
        $cookie = (string) config('session.storefront_cookie', config('session.cookie'));
        $seen = null;
        $next = function (Request $r) use (&$seen) {
            $seen = $r->headers->get('Origin');

            return new Response('ok');
        };

        $crossSite = Request::create('/api/v1/graphql', 'GET', [], [$cookie => 'x', 'XSRF-TOKEN' => 'y']);
        $crossSite->headers->set('Sec-Fetch-Site', 'cross-site');
        $middleware->handle($crossSite, $next);
        $this->assertNull($seen);

        $sameOrigin = Request::create('/api/v1/graphql', 'GET', [], [$cookie => 'x']);
        $sameOrigin->headers->set('Sec-Fetch-Site', 'same-origin');
        $middleware->handle($sameOrigin, $next);
        $this->assertNotNull($seen);
    }

    public function test_gift_card_wallet_does_not_match_by_email(): void
    {
        $this->seed();
        $buyer = $this->customer('buyer@example.test');
        $other = $this->customer('victim@example.test');
        $product = Product::query()->firstOrFail();
        GiftCard::query()->create([
            'product_id' => $product->id,
            'customer_id' => $buyer->id,
            'code' => 'GIFTH5'.strtoupper(uniqid()),
            'initial_balance' => 50,
            'current_balance' => 50,
            'selected_amount' => 50,
            'recipient_email' => 'victim@example.test',
            'status' => 'active',
            'issued_at' => now(),
        ]);

        // An account that switches its email to the recipient's must not list the card.
        $this->assertSame([], app(GiftCardService::class)->walletFor($other));
        $this->assertCount(1, app(GiftCardService::class)->walletFor($buyer));
    }

    public function test_graphql_response_cache_only_shares_catalog_queries(): void
    {
        $this->seed();
        $header = \App\Domain\Api\Graphql\GraphqlShopResponseCache::HEADER;

        $this->postJson('/api/v1/graphql', ['query' => '{ __typename }'])
            ->assertOk()->assertHeader($header, 'MISS');
        $this->postJson('/api/v1/graphql', ['query' => '{ cart { __typename } }'])
            ->assertHeader($header, 'BYPASS');
        $this->postJson('/api/v1/graphql', ['query' => '{ collectionGetCheckoutAddresses { __typename } }'])
            ->assertHeader($header, 'BYPASS');
        // A mutation keyword hidden from the old substring check (no trailing space).
        $this->postJson('/api/v1/graphql', ['query' => "query{__typename}\nmutation{__typename}", 'operationName' => null])
            ->assertHeader($header, 'BYPASS');
    }

    private function enableGoogle(): void
    {
        ShopSetting::put('customers.social.google.enabled', true);
        ShopSetting::put('customers.social.google.client_id', 'our-client.apps.googleusercontent.com');
        SocialLogin::putSecret('google', 'our-secret');
    }

    /** @param  array<string, mixed>  $userinfo */
    private function fakeGoogle(string $aud, array $userinfo): void
    {
        Http::fake([
            'oauth2.googleapis.com/tokeninfo*' => Http::response(['aud' => $aud, 'azp' => $aud]),
            'openidconnect.googleapis.com/*' => Http::response($userinfo),
        ]);
    }

    private function socialLogin(): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/graphql', [
            'query' => 'mutation { createSocialLogin(provider: "google", accessToken: "tok") { success code token } }',
        ]);
    }

    public function test_social_login_rejects_tokens_issued_to_another_app(): void
    {
        $this->seed();
        $this->enableGoogle();
        $victim = $this->customer('victim@example.test');
        $this->fakeGoogle('someone-elses-app', ['sub' => 'g-1', 'email' => 'victim@example.test', 'email_verified' => true]);

        $res = $this->socialLogin();
        $this->assertFalse((bool) $res->json('data.createSocialLogin.success'), (string) $res->getContent());
        $this->assertSame('SOCIAL_TOKEN_AUDIENCE', $res->json('data.createSocialLogin.code'));
        $this->assertNull($victim->fresh()->google_id);
    }

    public function test_social_login_needs_a_provider_verified_email(): void
    {
        $this->seed();
        $this->enableGoogle();
        $victim = $this->customer('victim@example.test');

        $this->fakeGoogle('our-client.apps.googleusercontent.com', ['sub' => 'g-1', 'email' => 'victim@example.test', 'email_verified' => false]);
        $this->assertSame('SOCIAL_EMAIL_UNVERIFIED', $this->socialLogin()->json('data.createSocialLogin.code'));
        $this->assertNull($victim->fresh()->google_id);
    }

    public function test_social_login_does_not_skip_the_second_factor(): void
    {
        $this->seed();
        $this->enableGoogle();
        $victim = $this->customer('victim@example.test');
        $victim->forceFill(['totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_confirmed_at' => now()])->save();
        $this->fakeGoogle('our-client.apps.googleusercontent.com', ['sub' => 'g-1', 'email' => 'victim@example.test', 'email_verified' => true]);
        $res = $this->socialLogin();
        $this->assertSame('MFA_REQUIRED', $res->json('data.createSocialLogin.code'), (string) $res->getContent());
        $this->assertNull($res->json('data.createSocialLogin.token'));
    }

    public function test_social_login_still_works_for_a_valid_token(): void
    {
        $this->seed();
        $this->enableGoogle();
        $this->fakeGoogle('our-client.apps.googleusercontent.com', ['sub' => 'g-2', 'email' => 'new@example.test', 'email_verified' => true, 'given_name' => 'New']);

        $res = $this->socialLogin();
        $this->assertTrue((bool) $res->json('data.createSocialLogin.success'), (string) $res->getContent());
        $this->assertNotEmpty($res->json('data.createSocialLogin.token'));
    }
}
