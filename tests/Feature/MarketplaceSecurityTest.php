<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\Brand;
use App\Domain\Catalog\Models\Product;
use App\Domain\Customer\Models\Customer;
use App\Domain\Marketplace\MarketplaceSettings;
use App\Domain\Marketplace\MarketplaceSubscriptionPlanSchema;
use App\Domain\Marketplace\Models\MarketplaceSubscriptionPlan;
use App\Domain\Marketplace\Models\Seller;
use App\Domain\Marketplace\Models\SellerEarning;
use App\Domain\Marketplace\Models\SellerLedgerEntry;
use App\Domain\Marketplace\Models\SellerOrder;
use App\Domain\Marketplace\Models\SellerProduct;
use App\Domain\Marketplace\Models\SellerReturn;
use App\Domain\Marketplace\Models\SellerWithdrawal;
use App\Domain\Marketplace\SellerPaymentRequestSchema;
use App\Domain\Marketplace\Services\SellerPaymentRequestService;
use App\Domain\Order\Models\Order;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Shipping\Models\ShippingMethod;
use App\Models\Admin;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Phase 20 — API & security hardening regression matrix.
 */
class MarketplaceSecurityTest extends MarketplaceTestCase
{

    /** @return array<string, mixed> */
    protected function applyPayload(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Ada',
            'last_name' => 'Seller',
            'shop_name' => 'Ada Market',
            'shop_slug' => 'ada-market',
            'profile_name' => 'Ada Shop',
            'email' => 'ada.seller@example.com',
            'phone' => '+1 555 0100',
            'contact_name' => 'Ada Seller',
            'contact_phone' => '+1 555 0100',
            'address_line1' => '12 Market Street',
            'city' => 'Austin',
            'postal_code' => '78701',
            'country_code' => 'US',
            'description' => 'Handmade goods',
        ], $overrides);
    }

    protected function registerCustomer(string $email): Customer
    {
        $this->postJson('/api/v1/auth/logout');
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Buyer',
            'email' => $email,
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ])->assertOk();

        return Customer::query()->where('email', $email)->firstOrFail();
    }

    /** @return array{0: Seller, 1: Customer, 2: Product} */
    protected function approvedSellerWithProduct(string $email, string $slug): array
    {
        $owner = $this->registerCustomer($email);
        $this->postJson('/api/v1/account/seller/apply', $this->applyPayload([
            'email' => str_replace('@', '.shop@', $email),
            'shop_name' => $slug.' Shop',
            'shop_slug' => $slug,
        ]))->assertCreated();

        $seller = Seller::query()->where('customer_id', $owner->id)->firstOrFail();
        $this->actingAs(Admin::query()->first(), 'admin')
            ->post('/admin/multivendor/seller-requests/'.$seller->id.'/review', ['action' => 'approve'])
            ->assertRedirect();
        \Illuminate\Support\Facades\Auth::guard('admin')->logout();

        $this->actingAs($owner, 'customer');
        $this->postJson('/api/v1/account/seller/products', [
            'name' => $slug.' Mug',
            'sku' => 'sku-'.substr(md5($slug), 0, 6),
            'price' => 25,
            'stock_qty' => 10,
            'is_enabled' => true,
        ])->assertCreated();

        $product = Product::query()->where('seller_id', $seller->id)->latest('id')->firstOrFail();
        SellerProduct::query()->where('product_id', $product->id)->update([
            'approval_status' => SellerProduct::STATUS_APPROVED,
            'is_enabled' => true,
        ]);
        $product->update(['is_enabled' => true, 'manage_stock' => true, 'stock_qty' => 10]);

        return [$seller->fresh(), $owner, $product->fresh()];
    }

    /** @return array<string, mixed> */
    protected function checkoutPayload(string $email = 'buyer@example.com'): array
    {
        $payment = PaymentMethod::query()->whereNull('seller_id')->where('is_enabled', true)->firstOrFail();
        $shipping = ShippingMethod::query()->whereNull('seller_id')->where('is_enabled', true)->firstOrFail();

        return [
            'email' => $email,
            'payment_method_id' => $payment->id,
            'shipping_method_id' => $shipping->id,
            'billing_address' => ['first_name' => 'Pat', 'line1' => '1 Main', 'city' => 'Austin', 'state' => 'TX', 'postal_code' => '78701', 'country_code' => 'US'],
            'shipping_address' => ['first_name' => 'Pat', 'line1' => '1 Main', 'city' => 'Austin', 'state' => 'TX', 'postal_code' => '78701', 'country_code' => 'US'],
        ];
    }

    protected function loginAs(Customer $customer): void
    {
        $this->postJson('/api/v1/auth/logout');
        $this->actingAs($customer, 'customer');
    }

    public function test_unauthenticated_customer_cannot_access_protected_account_apis(): void
    {
        $this->seed();
        $this->getJson('/api/v1/account/orders')->assertUnauthorized();
        $this->getJson('/api/v1/account/seller/dashboard')->assertUnauthorized();
        $this->postJson('/api/v1/account/seller/apply', $this->applyPayload())->assertUnauthorized();
    }

    public function test_plain_customer_cannot_access_seller_portal(): void
    {
        $this->seed();
        $customer = $this->registerCustomer('buyer-only@example.com');
        $this->actingAs($customer, 'customer');

        $this->getJson('/api/v1/account/seller/dashboard')->assertForbidden();
        $this->getJson('/api/v1/account/seller/orders')->assertForbidden();
        $this->postJson('/api/v1/account/seller/products', [
            'name' => 'Blocked',
            'price' => 10,
            'stock_qty' => 1,
        ])->assertForbidden();
    }

    public function test_pending_seller_cannot_access_seller_portal(): void
    {
        $this->seed();
        $customer = $this->registerCustomer('pending@example.com');
        $this->postJson('/api/v1/account/seller/apply', $this->applyPayload([
            'email' => 'pending.shop@example.com',
            'shop_slug' => 'pending-shop',
        ]))->assertCreated();

        $this->actingAs($customer, 'customer');
        $this->getJson('/api/v1/account/seller/dashboard')->assertForbidden();
    }

    public function test_customer_cannot_read_another_customers_order(): void
    {
        $this->seed();
        MarketplaceSettings::save(['auto_approve_products' => true]);
        [, , $product] = $this->approvedSellerWithProduct('seller@example.com', 'sec-shop');

        $this->postJson('/api/v1/auth/logout');
        $buyerA = $this->registerCustomer('buyer-a@example.com');
        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();
        $placed = $this->postJson('/api/v1/checkout', $this->checkoutPayload('buyer-a@example.com'))->assertCreated();
        $number = (string) $placed->json('order.number');

        $buyerB = $this->registerCustomer('buyer-b@example.com');
        $this->actingAs($buyerB, 'customer');
        $this->getJson('/api/v1/account/orders/'.$number)->assertNotFound();
    }

    public function test_seller_cannot_access_peer_orders_products_returns_or_shipments(): void
    {
        $this->seed();
        MarketplaceSettings::save(['auto_approve_products' => true]);
        [$sellerA, $ownerA, $productA] = $this->approvedSellerWithProduct('a@example.com', 'sec-a');
        [$sellerB, $ownerB, $productB] = $this->approvedSellerWithProduct('b@example.com', 'sec-b');

        $this->postJson('/api/v1/auth/logout');
        $this->registerCustomer('buyer@example.com');
        $this->postJson('/api/v1/cart', ['product_id' => $productA->id, 'qty' => 1])->assertOk();
        $this->postJson('/api/v1/checkout', $this->checkoutPayload())->assertCreated();
        Order::query()->latest('id')->firstOrFail()->update(['payment_status' => 'paid']);

        $orderA = SellerOrder::query()->where('seller_id', $sellerA->id)->firstOrFail();
        $this->loginAs($ownerA);
        $shipA = $this->postJson('/api/v1/account/seller/orders/'.$orderA->id.'/shipments', ['tracking_number' => 'TRK-A'])
            ->assertCreated()
            ->json('shipment.id');

        $returnA = SellerReturn::query()->create([
            'seller_id' => $sellerA->id,
            'seller_order_id' => $orderA->id,
            'order_id' => $orderA->order_id,
            'customer_id' => Order::query()->find($orderA->order_id)?->customer_id,
            'number' => 'RET-SEC-1',
            'status' => 'requested',
            'reason' => 'test',
        ]);

        $this->loginAs($ownerB);
        $this->getJson('/api/v1/account/seller/orders/'.$orderA->id)->assertNotFound();
        $this->patchJson('/api/v1/account/seller/orders/'.$orderA->id, ['status' => 'processing'])->assertNotFound();
        $this->getJson('/api/v1/account/seller/products/'.$productA->id)->assertNotFound();
        $this->patchJson('/api/v1/account/seller/products/'.$productA->id, [
            'name' => 'Hijack',
            'price' => 1,
            'stock_qty' => 1,
        ])->assertNotFound();
        $this->postJson('/api/v1/account/seller/products/'.$productA->id.'/inventory/adjust', [
            'delta' => -1,
        ])->assertForbidden();
        $this->patchJson('/api/v1/account/seller/shipments/'.$shipA, ['tracking_number' => 'evil'])->assertNotFound();
        $this->postJson('/api/v1/account/seller/returns/'.$returnA->id.'/approve')->assertNotFound();

        // Peer resources remain untouched.
        $this->assertSame((int) $sellerA->id, (int) $productA->fresh()->seller_id);
        $this->assertSame((int) $sellerB->id, (int) $productB->fresh()->seller_id);
        $this->assertSame('requested', $returnA->fresh()->status);
    }

    public function test_application_mass_assignment_cannot_set_commission_or_status(): void
    {
        $this->seed();
        $default = MarketplaceSettings::defaultCommission();
        $this->registerCustomer('mass@example.com');
        $this->postJson('/api/v1/account/seller/apply', $this->applyPayload([
            'email' => 'mass.shop@example.com',
            'shop_slug' => 'mass-shop',
            'status' => 'approved',
            'commission_rate' => 1,
            'reviewed_by' => 999,
        ]))->assertCreated();

        $seller = Seller::query()->where('shop_slug', 'mass-shop')->firstOrFail();
        $this->assertSame(Seller::STATUS_PENDING, $seller->status);
        $this->assertSame((float) $default, (float) $seller->commission_rate);
        $this->assertNull($seller->reviewed_by);
    }

    public function test_payout_request_ignores_client_status_and_cannot_overdraw(): void
    {
        $this->seed();
        MarketplaceSettings::save(['auto_approve_products' => true]);
        [$seller, $owner] = array_slice($this->approvedSellerWithProduct('pay@example.com', 'pay-shop'), 0, 2);

        SellerEarning::query()->create([
            'seller_id' => $seller->id,
            'gross_amount' => 50,
            'commission_amount' => 5,
            'net_amount' => 45,
            'status' => SellerEarning::STATUS_AVAILABLE,
        ]);
        SellerLedgerEntry::query()->create([
            'seller_id' => $seller->id,
            'entry_type' => SellerLedgerEntry::TYPE_ORDER_EARNING,
            'direction' => SellerLedgerEntry::DIRECTION_CREDIT,
            'amount' => 45,
            'currency_code' => 'USD',
            'reference' => 'sec:test:'.$seller->id,
            'description' => 'Test credit',
        ]);

        $this->loginAs($owner);
        $this->postJson('/api/v1/account/seller/payouts', [
            'amount' => 45,
            'status' => 'paid',
            'payout_status' => 'paid',
        ])->assertCreated();

        $row = SellerWithdrawal::query()->firstOrFail();
        $this->assertSame(SellerWithdrawal::STATUS_REQUESTED, $row->status);

        $this->postJson('/api/v1/account/seller/payouts', [
            'amount' => 1,
            'status' => 'paid',
        ])->assertUnprocessable();
    }

    public function test_invalid_seller_order_status_transition_is_rejected(): void
    {
        $this->seed();
        MarketplaceSettings::save(['auto_approve_products' => true]);
        [, $owner, $product] = $this->approvedSellerWithProduct('stat@example.com', 'stat-shop');

        $this->postJson('/api/v1/auth/logout');
        $this->registerCustomer('buyer@example.com');
        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();
        $this->postJson('/api/v1/checkout', $this->checkoutPayload())->assertCreated();
        Order::query()->latest('id')->firstOrFail()->update(['payment_status' => 'paid']);

        $so = SellerOrder::query()->firstOrFail();
        $this->loginAs($owner);
        $ship = $this->postJson('/api/v1/account/seller/orders/'.$so->id.'/shipments', [
            'tracking_number' => 'T-SEC',
        ])->assertCreated()->json('shipment.id');
        $this->postJson('/api/v1/account/seller/shipments/'.$ship.'/ship', ['tracking_number' => 'T-SEC'])->assertOk();

        $this->patchJson('/api/v1/account/seller/orders/'.$so->id, ['status' => 'cancelled'])
            ->assertStatus(422);
        $this->patchJson('/api/v1/account/seller/orders/'.$so->id, ['status' => 'shipped'])
            ->assertStatus(422);
        $this->assertSame('shipped', $so->fresh()->status);
    }

    public function test_account_orders_pagination_cannot_request_unbounded_page_size(): void
    {
        $this->seed();
        $customer = $this->registerCustomer('pages@example.com');
        $this->actingAs($customer, 'customer');

        $response = $this->getJson('/api/v1/account/orders?per_page=1000000');
        $response->assertOk();
        $this->assertLessThanOrEqual(50, (int) $response->json('orders.per_page'));
    }

    // ---- Audit findings M11-M15 ------------------------------------------

    private const EVIL = '<p>Hello <strong>shop</strong></p>'
        .'<div style="position:fixed;top:0;left:0;width:100%;height:100%" class="overlay" onclick="steal()">Login again</div>'
        .'<a href="javascript:alert(1)" onmouseover="x()">bad</a>'
        .'<a href="https://example.com/ok" style="color:red">ok</a>'
        .'<img src="https://evil.test/a.png" onerror="x()">'
        .'<script>alert(1)</script>';

    private Customer $owner;

    private Seller $seller;

    private string $suffix;

    /** Seeds, then creates an approved seller for the M11-M15 regression tests. */
    private function bootSellerFixture(): void
    {
        $this->seed();
        SellerPaymentRequestSchema::ensure();
        $this->suffix = strtolower(substr(uniqid(), -6));
        [$this->owner, $this->seller] = $this->approvedSeller();
    }

    // ---- M11 ------------------------------------------------------------

    public function test_shop_rich_text_is_sanitized_on_save_and_on_public_output(): void
    {
        $this->bootSellerFixture();
        $this->actingAs($this->owner, 'customer')->patchJson('/api/v1/account/seller/shop', [
            'shop_name' => $this->seller->shop_name,
            'shop_slug' => $this->seller->shop_slug,
            'address_line1' => '1 Test St',
            'city' => 'Austin',
            'postal_code' => '78701',
            'country_code' => 'US',
            'description' => self::EVIL,
            'store_policy' => self::EVIL,
            'shipping_policy' => self::EVIL,
            'return_policy' => self::EVIL,
            'vacation_message' => self::EVIL,
        ])->assertOk();

        $fresh = $this->seller->fresh(['translations']);
        foreach (['description', 'store_policy', 'shipping_policy', 'return_policy', 'vacation_message'] as $field) {
            $this->assertSafeSellerHtml((string) $fresh->{$field}, 'stored '.$field);
            foreach ($fresh->translations as $row) {
                $this->assertSafeSellerHtml((string) $row->{$field}, 'stored translation '.$field);
            }
        }

        // Rows saved before the fix (bypassing the model) are still cleaned on output.
        DB::table('sellers')->where('id', $this->seller->id)->update([
            'description' => self::EVIL, 'store_policy' => self::EVIL, 'shipping_policy' => self::EVIL,
            'return_policy' => self::EVIL, 'vacation_message' => self::EVIL,
        ]);
        DB::table('seller_translations')->where('seller_id', $this->seller->id)->update([
            'description' => self::EVIL, 'store_policy' => self::EVIL, 'shipping_policy' => self::EVIL,
            'return_policy' => self::EVIL, 'vacation_message' => self::EVIL,
        ]);
        $this->flushSession();
        auth('customer')->logout();

        $shop = $this->getJson('/api/v1/catalog/seller/'.$this->seller->shop_slug)->assertOk();
        foreach (['description', 'store_policy', 'shipping_policy', 'return_policy', 'vacation_message'] as $field) {
            $html = (string) $shop->json('shop.'.$field);
            $this->assertSafeSellerHtml($html, 'public '.$field);
            $this->assertStringContainsString('<strong>shop</strong>', $html);
            $this->assertStringContainsString('href="https://example.com/ok"', $html);
        }
    }

    // ---- M12 ------------------------------------------------------------

    public function test_seller_brand_description_is_sanitized_and_disabled_brands_are_hidden(): void
    {
        $this->bootSellerFixture();
        $created = $this->actingAs($this->owner, 'customer')->postJson('/api/v1/account/seller/brands', [
            'name' => 'Evil Brand',
            'slug' => 'evil-brand',
            'description' => self::EVIL,
            'short_description' => self::EVIL,
            'is_enabled' => true,
        ])->assertCreated();
        $brand = Brand::query()->with('translations')->findOrFail((int) $created->json('row.brand_id'));
        $slug = (string) $brand->translations->first()->slug;
        $this->assertSafeSellerHtml((string) $brand->translations->first()->description, 'stored brand description');

        // Legacy row saved before the fix.
        DB::table('brand_translations')->where('brand_id', $brand->id)->update(['description' => self::EVIL]);
        $this->flushSession();
        auth('customer')->logout();

        $page = $this->getJson('/api/v1/catalog/brand/'.$slug)->assertOk();
        $this->assertSafeSellerHtml((string) $page->json('brand.description'), 'public brand description');
        $this->assertStringContainsString('<strong>shop</strong>', (string) $page->json('brand.description'));

        $brand->forceFill(['is_enabled' => false])->save();
        Cache::flush(); // public storefront API response cache
        $this->getJson('/api/v1/catalog/brand/'.$slug)->assertNotFound();
    }

    // ---- M13 ------------------------------------------------------------

    public function test_hidden_customers_are_stripped_from_every_seller_order_response(): void
    {
        $this->bootSellerFixture();
        $order = $this->sellerOrder();
        MarketplaceSettings::save(['can_view_customers' => false]);
        $this->actingAs($this->owner, 'customer');

        $responses = [
            'list' => $this->getJson('/api/v1/account/seller/orders')->assertOk()->getContent(),
            'detail' => $this->getJson('/api/v1/account/seller/orders/'.$order->id)->assertOk()->getContent(),
            'dashboard' => $this->getJson('/api/v1/account/seller/dashboard')->assertOk()->getContent(),
            'export' => $this->get('/api/v1/account/seller/exports/orders')->assertOk()->streamedContent(),
            'invoice' => $this->get('/api/v1/account/seller/orders/'.$order->id.'/invoice')->assertOk()->getContent(),
            'slip' => $this->get('/api/v1/account/seller/orders/'.$order->id.'/delivery-slip')->assertOk()->getContent(),
        ];
        foreach ($responses as $where => $body) {
            $this->assertStringNotContainsString('buyer-'.$this->suffix.'@example.com', $body, $where);
            $this->assertStringNotContainsString('42 Secret Lane', $body, $where);
            $this->assertStringNotContainsString('555-0199', $body, $where);
            $this->assertStringNotContainsString('tok_secret_ref', $body, $where);
        }

        // Setting on: the seller still sees the customer.
        MarketplaceSettings::save(['can_view_customers' => true]);
        $this->assertStringContainsString(
            'buyer-'.$this->suffix.'@example.com',
            $this->getJson('/api/v1/account/seller/orders/'.$order->id)->assertOk()->getContent()
        );
    }

    // ---- M14 ------------------------------------------------------------

    public function test_payment_request_requires_paid_order_with_released_earnings(): void
    {
        $this->bootSellerFixture();
        $unpaid = $this->sellerOrder(['payment_status' => 'pending', 'status' => 'processing']);
        $this->earning($unpaid, SellerEarning::STATUS_PENDING);
        $held = $this->sellerOrder();
        $this->earning($held, SellerEarning::STATUS_PENDING);

        $this->actingAs($this->owner, 'customer');
        $this->postJson('/api/v1/account/seller/orders/'.$unpaid->id.'/request-payment')->assertStatus(422);
        $this->postJson('/api/v1/account/seller/orders/'.$held->id.'/request-payment')->assertStatus(422);
        $this->assertNull($unpaid->fresh()->seller_payout_status);
        $this->assertNull($held->fresh()->seller_payout_status);
    }

    public function test_withdrawal_and_payment_request_cannot_pay_the_same_earnings_twice(): void
    {
        $this->bootSellerFixture();
        $a = $this->sellerOrder();
        $this->earning($a, SellerEarning::STATUS_AVAILABLE);
        $this->actingAs($this->owner, 'customer');

        // Withdrawal first: the payment request for the same funds must fail.
        $this->postJson('/api/v1/account/seller/payouts', ['amount' => 90])->assertCreated();
        $this->postJson('/api/v1/account/seller/orders/'.$a->id.'/request-payment')->assertStatus(422);

        // Payment request first: the withdrawal pool must exclude those funds.
        $b = $this->sellerOrder();
        $this->earning($b, SellerEarning::STATUS_AVAILABLE);
        $this->postJson('/api/v1/account/seller/orders/'.$b->id.'/request-payment')->assertOk();
        $this->assertSame(SellerPaymentRequestService::STATUS_REQUESTED, $b->fresh()->seller_payout_status);
        $this->assertSame(0.0, (float) $this->getJson('/api/v1/account/seller/payouts')->json('available'));
        $this->postJson('/api/v1/account/seller/payouts', ['amount' => 90])->assertStatus(422);
    }

    // ---- M15 ------------------------------------------------------------

    /**
     * @return iterable<string, array{0: list<string>|null, 1: array<string, int>}>
     */
    public static function planCases(): iterable
    {
        yield 'no active plan' => [null, [
            'GET /products' => 403, 'GET /orders' => 403, 'GET /earnings' => 403,
            'GET /discounts' => 403, 'GET /plans' => 200,
        ]];
        yield 'catalog-only plan' => [['catalog', 'dashboard'], [
            'GET /products' => 200, 'GET /brands' => 200, 'GET /orders' => 403,
            'GET /earnings' => 403, 'GET /discounts' => 403, 'GET /plans' => 200,
        ]];
    }

    #[DataProvider('planCases')]
    public function test_plan_permissions_apply_to_the_whole_seller_api(?array $permissions, array $expected): void
    {
        $this->bootSellerFixture();
        MarketplaceSubscriptionPlanSchema::ensure();
        MarketplaceSettings::save(['subscription_plans_enabled' => true]);
        if ($permissions !== null) {
            $plan = $this->actingAs(Admin::query()->firstOrFail(), 'admin')
                ->postJson('/api/v1/console/marketplace/subscription-plans', [
                    'name' => 'Limited '.$this->suffix,
                    'code' => 'limited-'.$this->suffix,
                    'price' => 0,
                    'billing_period' => MarketplaceSubscriptionPlan::PERIOD_MONTH,
                    'permissions' => $permissions,
                    'is_enabled' => true,
                ])->assertCreated();
            $this->actingAs(Admin::query()->firstOrFail(), 'admin')->postJson(
                '/api/v1/console/marketplace/subscription-plans/'.(int) $plan->json('data.id').'/assign',
                ['seller_id' => $this->seller->id]
            )->assertCreated();
            $this->flushSession();
            auth('admin')->logout();
        }

        $this->actingAs($this->owner, 'customer');
        foreach ($expected as $route => $status) {
            [$method, $path] = explode(' ', $route, 2);
            $this->json($method, '/api/v1/account/seller'.$path)->assertStatus($status);
        }
    }

    // ---- helpers --------------------------------------------------------

    private function assertSafeSellerHtml(string $html, string $where): void
    {
        foreach (['<script', 'style=', 'class=', 'onclick', 'onerror', 'onmouseover', 'javascript:', '<img', '<div', 'position:fixed'] as $needle) {
            $this->assertStringNotContainsStringIgnoringCase($needle, $html, $where.' still contains '.$needle);
        }
    }

    /**
     * @return array{0: Customer, 1: Seller}
     */
    private function approvedSeller(): array
    {
        $email = 'msec-'.$this->suffix.'@example.test';
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Sec Seller',
            'email' => $email,
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ])->assertOk();
        $owner = Customer::query()->where('email', $email)->firstOrFail();
        $this->actingAs($owner, 'customer')->postJson('/api/v1/account/seller/apply', [
            'shop_name' => 'Sec Shop '.$this->suffix,
            'shop_slug' => 'sec-shop-'.$this->suffix,
            'profile_name' => 'Sec Profile '.$this->suffix,
            'first_name' => 'Sec',
            'last_name' => 'Seller',
            'phone' => '555-0100',
            'email' => $email,
            'contact_name' => 'Sec Seller',
            'contact_phone' => '555-0100',
            'address_line1' => '1 Test St',
            'city' => 'Austin',
            'postal_code' => '78701',
            'country_code' => 'US',
            'description' => 'Sec seller',
        ])->assertSuccessful();
        $seller = Seller::query()->where('shop_slug', 'sec-shop-'.$this->suffix)->firstOrFail();
        $this->flushSession();
        auth('customer')->logout();
        $this->actingAs(Admin::query()->firstOrFail(), 'admin')->postJson(
            '/api/v1/console/marketplace/sellers/'.$seller->id.'/review',
            ['action' => 'approve', 'commission_rate' => 10]
        )->assertOk();
        $this->flushSession();
        auth('admin')->logout();

        return [$owner, $seller->fresh()];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function sellerOrder(array $overrides = []): SellerOrder
    {
        static $n = 0;
        $n++;
        $address = [
            'first_name' => 'Bea', 'last_name' => 'Buyer', 'line1' => '42 Secret Lane',
            'city' => 'Austin', 'postal_code' => '78701', 'country_code' => 'US', 'phone' => '555-0199',
            'email' => 'buyer-'.$this->suffix.'@example.com',
        ];
        $core = Order::createTrusted([
            'number' => 'MSEC-'.$this->suffix.'-'.$n,
            'email' => 'buyer-'.$this->suffix.'@example.com',
            'status' => 'completed',
            'payment_status' => $overrides['payment_status'] ?? 'paid',
            'currency_code' => 'USD',
            'subtotal' => 100, 'tax_total' => 0, 'shipping_total' => 0, 'discount_total' => 0, 'grand_total' => 100,
            'billing_address' => $address,
            'shipping_address' => $address,
            'payment_details' => ['reference' => 'tok_secret_ref'],
        ]);

        return SellerOrder::createTrusted(array_merge([
            'seller_id' => $this->seller->id,
            'order_id' => $core->id,
            'number' => 'SO-MSEC-'.$this->suffix.'-'.$n,
            'customer_email' => 'buyer-'.$this->suffix.'@example.com',
            'currency_code' => 'USD',
            'status' => 'completed',
            'payment_status' => 'paid',
            'subtotal' => 100, 'tax_total' => 0, 'shipping_total' => 0, 'discount_total' => 0,
            'commission_total' => 10, 'earning_total' => 90, 'grand_total' => 100,
            'billing_address' => $address,
            'shipping_address' => $address,
        ], $overrides));
    }

    private function earning(SellerOrder $order, string $status): SellerEarning
    {
        return SellerEarning::query()->forceCreate([
            'seller_id' => $this->seller->id,
            'seller_order_id' => $order->id,
            'order_id' => $order->order_id,
            'gross_amount' => 100,
            'commission_amount' => 10,
            'net_amount' => 90,
            'refunded_gross' => 0,
            'refunded_commission' => 0,
            'refunded_net' => 0,
            'paid_net' => 0,
            'commission_rate' => 10,
            'status' => $status,
        ]);
    }
}
