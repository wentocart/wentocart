<?php

namespace Tests\Feature;

use App\Domain\Api\Models\StorefrontApiKey;
use App\Domain\Catalog\Models\Attachment;
use App\Domain\Catalog\Models\Product;
use App\Domain\Customer\Models\Customer;
use App\Domain\Customer\Models\Review;
use App\Domain\Customer\Models\WishlistShare;
use App\Domain\Customer\SupportSettings;
use App\Domain\Order\Models\Order;
use App\Domain\Settings\ShopSetting;
use App\Domain\Store\Models\Store;
use App\Domain\Store\StoreContext;
use App\Mail\ShopHtmlMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Second review, storefront/customer side: R21-R25 and the related Low items.
 */
class StorefrontAuthHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Password1a';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        ShopSetting::put('performance.api_cache', false);
        Cache::flush();
    }

    protected function customer(array $attrs = []): Customer
    {
        return Customer::factory()->create(array_merge([
            'store_id' => app(StoreContext::class)->requireId(),
            'password' => self::PASSWORD,
        ], $attrs));
    }

    protected function product(array $attrs = []): Product
    {
        $sku = 'SAH-'.uniqid();
        $product = Product::query()->create(array_merge([
            'type' => 'simple', 'sku' => $sku, 'price' => 40, 'stock_qty' => 10,
            'stock_status' => 'in_stock', 'is_enabled' => true,
        ], $attrs));
        $product->translations()->create(['language_code' => 'en', 'name' => 'Item '.$sku, 'slug' => strtolower($sku)]);

        return $product;
    }

    protected function graphql(string $query, array $variables = [], array $headers = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($headers)->postJson('/api/v1/graphql', ['query' => $query, 'variables' => $variables ?: null]);
    }

    /** @return array<string, array{string}> */
    public static function restTokenLogins(): array
    {
        return [
            'customer/login' => ['/api/v1/customer/login'],
            'store/customer/login' => ['/api/v1/store/customer/login'],
        ];
    }

    // ---- R21: every password login applies the same checks ----

    #[DataProvider('restTokenLogins')]
    public function test_rest_token_login_does_not_skip_the_sms_step(string $uri): void
    {
        ShopSetting::put('auth.sms_otp', true);
        $customer = $this->customer(['phone' => '+15551230001']);

        $this->postJson($uri, ['email' => $customer->email, 'password' => self::PASSWORD])
            ->assertForbidden()
            ->assertJsonPath('sms_required', true)
            ->assertJsonMissingPath('token');
        $this->assertSame(0, $customer->tokens()->count());
    }

    public function test_graphql_login_does_not_skip_the_sms_step(): void
    {
        ShopSetting::put('auth.sms_otp', true);
        $customer = $this->customer(['phone' => '+15551230002']);

        $res = $this->graphql('mutation ($e: String!, $p: String!) { customerLogin(email: $e, password: $p) { access_token } }', [
            'e' => $customer->email, 'p' => self::PASSWORD,
        ])->assertOk();

        $this->assertNotEmpty($res->json('errors'));
        $this->assertNull($res->json('data.customerLogin.access_token'));
        $this->assertSame(0, $customer->tokens()->count());
    }

    public function test_graphql_login_requires_email_verification(): void
    {
        ShopSetting::put('customers.email_verification', 'required');
        $customer = $this->customer(['email_verified_at' => null]);

        $res = $this->graphql('mutation ($e: String!, $p: String!) { customerLogin(email: $e, password: $p) { access_token } }', [
            'e' => $customer->email, 'p' => self::PASSWORD,
        ])->assertOk();

        $this->assertStringContainsString('verify your email', (string) $res->json('errors.0.message'));
        $this->assertSame(0, $customer->tokens()->count());
    }

    public function test_rest_token_login_limits_guesses_per_account_across_ips(): void
    {
        $customer = $this->customer();
        for ($i = 1; $i <= 15; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.$i])
                ->postJson('/api/v1/store/customer/login', ['email' => $customer->email, 'password' => 'Wrong-'.$i])
                ->assertStatus(401);
        }

        // Correct password from a fresh IP: the account is locked for the minute.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])
            ->postJson('/api/v1/store/customer/login', ['email' => $customer->email, 'password' => self::PASSWORD])
            ->assertStatus(429);
        $this->assertSame(0, $customer->tokens()->count());
    }

    public function test_graphql_runs_one_login_per_request(): void
    {
        $customer = $this->customer();

        $res = $this->graphql('mutation {
            a: customerLogin(email: "'.$customer->email.'", password: "'.self::PASSWORD.'") { access_token }
            b: customerLogin(email: "'.$customer->email.'", password: "'.self::PASSWORD.'") { access_token }
        }')->assertOk();

        $messages = collect($res->json('errors'))->pluck('message')->all();
        $this->assertContains('Only one sign-in is allowed per request.', $messages);
        $this->assertSame(1, $customer->tokens()->count());
    }

    public function test_rest_token_login_still_issues_a_token_for_plain_accounts(): void
    {
        $customer = $this->customer();

        $this->postJson('/api/v1/store/customer/login', ['email' => $customer->email, 'password' => self::PASSWORD])
            ->assertCreated()
            ->assertJsonPath('success', true);
        $this->assertSame(1, $customer->tokens()->count());
    }

    // ---- R22: REST profile update ----

    public function test_rest_profile_password_change_applies_password_rules(): void
    {
        $customer = $this->customer();
        $plain = $customer->createToken('shop')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$plain)
            ->putJson('/api/v1/customer/profile', [
                'currentPassword' => self::PASSWORD,
                'password' => 'abc',
                'confirmPassword' => 'abc',
            ])->assertStatus(400);

        $this->assertTrue(Hash::check(self::PASSWORD, (string) $customer->fresh()->password));
    }

    public function test_rest_profile_password_change_revokes_other_tokens(): void
    {
        $customer = $this->customer();
        $current = $customer->createToken('shop')->plainTextToken;
        $other = $customer->createToken('stolen')->plainTextToken;
        $oldRemember = (string) $customer->remember_token;

        $this->withHeader('Authorization', 'Bearer '.$current)
            ->putJson('/api/v1/store/customer-profile-updates/'.$customer->id, [
                'currentPassword' => self::PASSWORD,
                'password' => 'NewPassw0rd',
                'confirmPassword' => 'NewPassw0rd',
            ])->assertOk();

        $this->assertTrue(Hash::check('NewPassw0rd', (string) $customer->fresh()->password));
        $this->assertNull(PersonalAccessToken::findToken($other), 'Other tokens must be revoked.');
        $this->assertNotNull(PersonalAccessToken::findToken($current), 'The token making the change stays.');
        $this->assertNotSame($oldRemember, (string) $customer->fresh()->remember_token);
    }

    public function test_rest_profile_phone_needs_sms_proof_when_mobile_login_is_on(): void
    {
        ShopSetting::put('auth.login_mobile_password', true);
        $customer = $this->customer(['phone' => null]);
        $plain = $customer->createToken('shop')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$plain)
            ->putJson('/api/v1/customer/profile', ['phone' => '15551239999'])
            ->assertStatus(400);
        $this->withHeader('Authorization', 'Bearer '.$plain)
            ->putJson('/api/v1/customer/profile', ['phone' => '+15551239999'])
            ->assertStatus(400);

        $this->assertNull($customer->fresh()->phone);
    }

    public function test_graphql_profile_phone_needs_sms_proof_when_mobile_login_is_on(): void
    {
        ShopSetting::put('auth.login_mobile_password', true);
        $customer = $this->customer(['phone' => null]);
        $plain = $customer->createToken('shop')->plainTextToken;

        $res = $this->graphql(
            'mutation { createCustomerProfileUpdate(phone: "+15551238888") { customerProfileUpdate { id } } }',
            [],
            ['Authorization' => 'Bearer '.$plain],
        )->assertOk();

        $this->assertNotEmpty($res->json('errors'));
        $this->assertNull($customer->fresh()->phone);
    }

    // ---- R23: guest EU withdrawal ----

    protected function euOrder(?Customer $owner, string $number, string $email): Order
    {
        $product = Product::query()->where('is_enabled', true)->where('type', 'simple')->firstOrFail();
        $order = Order::createTrusted([
            'number' => $number,
            'customer_id' => $owner?->id,
            'email' => $email,
            'status' => 'delivered',
            'currency_code' => 'EUR',
            'payment_status' => 'paid',
            'billing_address' => ['country_code' => 'DE', 'postal_code' => '10115'],
            'shipping_address' => ['country_code' => 'DE', 'postal_code' => '10115'],
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);
        $order->items()->create([
            'product_id' => $product->id, 'sku' => $product->sku, 'name' => 'EU item',
            'qty' => 1, 'unit_price' => 20, 'total' => 20,
        ]);

        return $order;
    }

    public function test_guest_withdrawal_needs_the_postal_code(): void
    {
        $order = $this->euOrder(null, 'EU-G-1', 'guest@example.test');

        $this->postJson('/api/v1/store/eu-withdrawals/guest', ['order_increment_id' => 'EU-G-1', 'email' => 'guest@example.test'])
            ->assertStatus(400);
        $this->postJson('/api/v1/store/eu-withdrawals/guest', ['order_increment_id' => 'EU-G-1', 'email' => 'guest@example.test', 'postal_code' => '99999'])
            ->assertNotFound();
        $this->assertDatabaseMissing('eu_withdrawal_requests', ['order_id' => $order->id]);

        $this->postJson('/api/v1/eu-withdrawals/guest', ['order_increment_id' => 'EU-G-1', 'email' => 'guest@example.test', 'postal_code' => '10 115'])
            ->assertCreated();
        $this->assertDatabaseHas('eu_withdrawal_requests', ['order_id' => $order->id]);
    }

    public function test_guest_withdrawal_refuses_registered_customer_orders(): void
    {
        $owner = $this->customer();
        $order = $this->euOrder($owner, 'EU-R-1', (string) $owner->email);

        $this->postJson('/api/v1/store/eu-withdrawals/guest', [
            'order_increment_id' => 'EU-R-1', 'email' => $owner->email, 'postal_code' => '10115',
        ])->assertNotFound()->assertJsonPath('message', 'Guest order not found.');
        $this->assertDatabaseMissing('eu_withdrawal_requests', ['order_id' => $order->id]);
    }

    // ---- R24: public API cache and the storefront key ----

    public function test_cached_keyed_response_is_not_served_without_the_key(): void
    {
        ShopSetting::put('performance.api_cache', true);
        ShopSetting::put('performance.catalog_ttl', '600');
        ShopSetting::put('api.require_storefront_key', true);
        Cache::flush();
        $plain = StorefrontApiKey::issue('test')['plain'];

        $this->withHeader('X-STOREFRONT-KEY', $plain)->getJson('/api/v1/store')->assertOk();
        $this->withHeader('X-STOREFRONT-KEY', $plain)->getJson('/api/v1/store')->assertOk()
            ->assertHeader('X-Wento-Cache', 'HIT');

        $this->flushHeaders();
        $this->getJson('/api/v1/store')->assertUnauthorized();
        $this->withHeader('X-STOREFRONT-KEY', 'pk_storefront_wrong')->getJson('/api/v1/store')->assertUnauthorized();
    }

    // ---- R25: staff links in emails sent from API requests ----

    public function test_support_email_from_api_uses_the_configured_host(): void
    {
        Mail::fake();
        Store::query()->first()?->update(['email' => 'merchant@example.test']);
        SupportSettings::save(['notify_email' => true, 'reply_email' => true, 'notify_addresses' => '']);

        $this->postJson('http://evil.example/api/v1/contact', [
            'name' => 'Ada', 'email' => 'ada@example.test', 'message' => 'Need help with an order.',
        ])->assertCreated();

        Mail::assertSent(ShopHtmlMail::class, function (ShopHtmlMail $mail) {
            return str_contains($mail->htmlBody, '/support/')
                && ! str_contains($mail->htmlBody, 'evil.example')
                && str_contains($mail->htmlBody, rtrim((string) config('app.url'), '/').'/');
        });
    }

    // ---- Low: installer entry points after install ----

    public function test_setup_entry_points_check_the_lock_first(): void
    {
        foreach (['setup/index.php', 'setup/api.php', 'setup/probe.php'] as $file) {
            $src = (string) file_get_contents(base_path($file));
            $lock = strpos($src, "installed.lock");
            $this->assertNotFalse($lock, $file);
            foreach (["require_once __DIR__.'/guard.php'", 'setup_permission_problems', 'PHP_VERSION'] as $later) {
                $at = strpos($src, $later);
                if ($at !== false) {
                    $this->assertLessThan($at, $lock, "{$file}: installed.lock must be checked before {$later}");
                }
            }
        }

        $lock = storage_path('app/installed.lock');
        $had = is_file($lock);
        if (! $had) {
            file_put_contents($lock, 'test');
        }
        try {
            $out = (string) shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('setup/probe.php')).' 2>&1');
            $this->assertStringNotContainsString(PHP_VERSION, $out);
            $out = (string) shell_exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg('$_GET[\'action\']=\'checks\';require '.var_export(base_path('setup/api.php'), true).';').' 2>&1');
            $this->assertStringNotContainsString(base_path(), $out);
            $this->assertStringContainsString('Not found', $out);
        } finally {
            if (! $had) {
                @unlink($lock);
            }
        }
    }

    // ---- Low: reviews ----

    protected function approvedReview(Customer $customer): Review
    {
        $product = Product::query()->where('is_enabled', true)->firstOrFail();
        Review::query()->where('product_id', $product->id)->where('customer_id', $customer->id)->delete();

        return Review::query()->create([
            'product_id' => $product->id, 'customer_id' => $customer->id, 'rating' => 5,
            'title' => 'Great', 'body' => 'Really good', 'status' => Review::STATUS_APPROVED, 'is_approved' => true,
        ]);
    }

    public function test_rest_review_edit_goes_back_to_moderation(): void
    {
        ShopSetting::put('reviews.moderation', 'required');
        $customer = $this->customer();
        $review = $this->approvedReview($customer);

        $this->actingAs($customer, 'customer')
            ->patchJson('/api/v1/store/reviews/'.$review->id, ['comment' => 'Now a spam link'])
            ->assertOk();

        $this->assertSame(Review::STATUS_PENDING, $review->fresh()->status);
        $this->assertFalse((bool) $review->fresh()->is_approved);
    }

    public function test_graphql_review_edit_goes_back_to_moderation(): void
    {
        ShopSetting::put('reviews.moderation', 'required');
        $customer = $this->customer();
        $review = $this->approvedReview($customer);
        $plain = $customer->createToken('shop')->plainTextToken;

        $this->graphql(
            'mutation { updateProductReview(id: "'.$review->id.'", comment: "Now a spam link") { productReview { id } } }',
            [],
            ['Authorization' => 'Bearer '.$plain],
        )->assertOk()->assertJsonMissingPath('errors');

        $this->assertSame(Review::STATUS_PENDING, $review->fresh()->status);
    }

    public function test_review_edit_stays_published_with_automatic_moderation(): void
    {
        ShopSetting::put('reviews.moderation', 'automatic');
        $customer = $this->customer();
        $review = $this->approvedReview($customer);

        $this->actingAs($customer, 'customer')
            ->patchJson('/api/v1/store/reviews/'.$review->id, ['comment' => 'Still great'])
            ->assertOk();

        $this->assertSame(Review::STATUS_APPROVED, $review->fresh()->status);
    }

    public function test_guest_review_cannot_overwrite_another_guest_review(): void
    {
        ShopSetting::put('reviews.who', 'everyone');
        ShopSetting::put('reviews.moderation', 'required');
        $product = Product::query()->where('is_enabled', true)->firstOrFail();
        $original = Review::query()->create([
            'product_id' => $product->id, 'customer_id' => null, 'guest_name' => 'Real',
            'guest_email' => 'real@example.test', 'rating' => 5, 'title' => 'Love it', 'body' => 'Five stars',
            'status' => Review::STATUS_APPROVED, 'is_approved' => true,
        ]);

        $this->postJson('/api/v1/store/reviews', [
            'productId' => $product->id, 'title' => 'Awful', 'comment' => 'One star', 'rating' => 1,
            'name' => 'Imposter', 'email' => 'real@example.test',
        ])->assertCreated();

        $original->refresh();
        $this->assertSame('Five stars', $original->body);
        $this->assertSame(Review::STATUS_APPROVED, $original->status);
        $this->assertSame(2, Review::query()->where('product_id', $product->id)->where('guest_email', 'real@example.test')->count());
    }

    // ---- Low: REST account delete ----

    public function test_rest_account_delete_needs_the_current_password(): void
    {
        ShopSetting::put('customers.allow_account_deletion', true);
        $customer = $this->customer();
        $plain = $customer->createToken('shop')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$plain)
            ->postJson('/api/v1/store/customer-profile-deletes/'.$customer->id)
            ->assertStatus(400);
        $this->assertSame($customer->email, $customer->fresh()->email);

        $this->withHeader('Authorization', 'Bearer '.$plain)
            ->postJson('/api/v1/store/customer-profile-deletes/'.$customer->id, ['password' => self::PASSWORD])
            ->assertStatus(201);
    }

    // ---- Low: downloadable links ----

    public function test_downloadable_links_list_only_public_documents_without_storage_path(): void
    {
        $public = $this->product();
        $paid = $this->product(['type' => 'downloadable']);
        $disabled = $this->product(['is_enabled' => false]);

        $make = fn (string $name) => Attachment::query()->create([
            'name' => $name, 'original_filename' => $name.'.pdf', 'stored_filename' => $name.'-x.pdf',
            'storage_path' => 'attachments/secret/'.$name.'-x.pdf', 'mime_type' => 'application/pdf', 'file_size' => 10,
        ]);
        $manual = $make('manual');
        $deliverable = $make('deliverable');
        $hidden = $make('hidden');
        $public->attachments()->attach($manual->id, ['role' => 'document']);
        $paid->attachments()->attach($deliverable->id, ['role' => 'paid']);
        $disabled->attachments()->attach($hidden->id, ['role' => 'document']);

        $all = $this->getJson('/api/v1/store/product-downloadable-links?per_page=50')->assertOk();
        $ids = collect($all->json())->pluck('id')->all();
        $this->assertContains($manual->id, $ids);
        $this->assertNotContains($deliverable->id, $ids);
        $this->assertNotContains($hidden->id, $ids);
        $this->assertStringNotContainsString('attachments/secret', $all->getContent());

        $samples = $this->getJson('/api/v1/store/product-downloadable-samples?per_page=50')->assertOk();
        $this->assertStringNotContainsString('attachments/secret', $samples->getContent());
        $this->assertNotContains($deliverable->id, collect($samples->json())->pluck('id')->all());

        $this->getJson('/api/v1/store/product-downloadable-links/'.$deliverable->id)->assertNotFound();
        $this->getJson('/api/v1/store/product-downloadable-samples/'.$hidden->id)->assertNotFound();
        $this->getJson('/api/v1/store/product_downloadable_link_translations/'.$deliverable->id)->assertNotFound();
        $this->getJson('/api/v1/store/products/'.$paid->id.'/downloadable-links')->assertOk()->assertExactJson([]);
        $this->assertStringNotContainsString('attachments/secret', $this->getJson('/api/v1/store/products/'.$public->id.'/downloadable-samples')->getContent());
    }

    // ---- Low: coupon guessing ----

    public function test_coupon_apply_locks_out_after_repeated_misses(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/v1/cart/coupon', ['code' => 'GUESS'.$i])->assertStatus(422);
        }
        $this->postJson('/api/v1/cart/coupon', ['code' => 'GUESS6'])->assertStatus(429);
    }

    // ---- Low: Google Merchant feed ----

    public function test_merchant_feed_respects_visibility_and_hidden_prices(): void
    {
        $visible = $this->product(['visibility' => 'both']);
        $hiddenProduct = $this->product(['visibility' => 'none']);

        $xml = $this->get('/feeds/google-merchant.xml')->assertOk()->getContent();
        $this->assertStringContainsString('<g:id>'.e($visible->sku).'</g:id>', $xml);
        $this->assertStringNotContainsString('<g:id>'.e($hiddenProduct->sku).'</g:id>', $xml);

        ShopSetting::put('products.hide_prices_guests', true);
        $xml = $this->get('/feeds/google-merchant.xml')->assertOk()->getContent();
        $this->assertStringNotContainsString('<g:price>', $xml);
    }

    // ---- Low: WebMCP and shared wishlist ----

    public function test_webmcp_wishlist_add_is_not_reachable_with_get(): void
    {
        $customer = $this->customer();
        $product = Product::query()->where('is_enabled', true)->whereNotNull('sku')->firstOrFail();

        $this->actingAs($customer, 'customer')
            ->get('/webmcp/wishlist/add?query='.rawurlencode((string) $product->sku))
            ->assertStatus(405);
        $this->assertFalse($customer->fresh()->wishlist()->where('product_id', $product->id)->exists());
    }

    public function test_shared_wishlist_hides_disabled_products(): void
    {
        $customer = $this->customer();
        $on = $this->product();
        $off = $this->product(['is_enabled' => false]);
        $customer->wishlist()->attach([$on->id, $off->id]);
        $share = WishlistShare::query()->create(['customer_id' => $customer->id, 'token' => 'share-token-1', 'is_enabled' => true]);

        $ids = collect($this->getJson('/api/v1/wishlist/shared/'.$share->token)->assertOk()->json('wishlist'))->pluck('id')->all();
        $this->assertContains($on->id, $ids);
        $this->assertNotContains($off->id, $ids);
    }
}
