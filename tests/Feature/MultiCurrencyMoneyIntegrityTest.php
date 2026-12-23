<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\GiftCard;
use App\Domain\Catalog\Models\Product;
use App\Domain\Customer\Models\Customer;
use App\Domain\Customer\Models\LoyaltyMovement;
use App\Domain\Customer\Services\LoyaltyService;
use App\Domain\Customer\Services\StoreCreditService;
use App\Domain\Localization\Models\Currency;
use App\Domain\Localization\Money;
use App\Domain\Marketplace\MarketplaceSettings;
use App\Domain\Marketplace\Models\Seller;
use App\Domain\Marketplace\Models\SellerEarning;
use App\Domain\Marketplace\Models\SellerLedgerEntry;
use App\Domain\Marketplace\Models\SellerOrder;
use App\Domain\Marketplace\Models\SellerProduct;
use App\Domain\Marketplace\Models\SellerWithdrawal;
use App\Domain\Marketplace\Payouts\StripeConnectPayoutDriver;
use App\Domain\Marketplace\Services\SellerEarningAvailabilityService;
use App\Domain\Marketplace\Services\SellerPayoutService;
use App\Domain\Marketplace\Services\SellerService;
use App\Domain\Order\Models\Order;
use App\Domain\Payment\CheckoutLifecycle;
use App\Domain\Payment\Contracts\PaymentGateway;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Payment\PaymentCaptureResult;
use App\Domain\Payment\PaymentGatewayRegistry;
use App\Domain\Platform\Upgrade\UpgradePatchRegistry;
use App\Domain\Settings\ShopSetting;
use App\Domain\Shipping\Models\ShippingMethod;
use App\Domain\Tax\Models\TaxRate;
use App\Models\Admin;
use Database\Upgrades\V1_1_0_MarketplaceCurrencySchema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Second review R4, R5, R6, R30 and loyalty rounding: money in a shop whose shopper
 * picked a currency other than the default (USD here). Gift card, store credit,
 * points and seller earnings are kept in the default currency; the shopper's
 * currency is only for what the shopper sees and pays.
 */
class MultiCurrencyMoneyIntegrityTest extends MarketplaceTestCase
{
    protected const ADDRESS = ['first_name' => 'Pat', 'line1' => '1 Main', 'city' => 'Austin', 'state' => 'TX', 'postal_code' => '78701', 'country_code' => 'US'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        // One currency worth far less than the default, one worth far more.
        Currency::query()->where('code', 'INR')->update(['exchange_rate' => 80, 'is_enabled' => true]);
        Currency::query()->where('code', 'GBP')->update(['exchange_rate' => 0.25, 'is_enabled' => true]);
        // Keep the arithmetic about currency only.
        TaxRate::query()->update(['rate' => 0]);
        Money::forgetCache();
        $this->assertSame('USD', Money::defaultCode());
    }

    /** @return array<string, array{0: string, 1: float}> */
    public static function currencies(): array
    {
        return [
            'rate above 1 (INR)' => ['INR', 80.0],
            'rate below 1 (GBP)' => ['GBP', 0.25],
        ];
    }

    protected function shopIn(string $currency): void
    {
        $this->withHeaders(['X-Wento-Currency' => $currency]);
    }

    protected function product(float $price = 100, string $sku = 'DEMO-001'): Product
    {
        $product = Product::query()->where('sku', $sku)->firstOrFail();
        $product->update(['price' => $price, 'is_enabled' => true, 'manage_stock' => false]);

        return $product->fresh();
    }

    protected function flatShipping(float $price, string $code = 'fx-flat'): ShippingMethod
    {
        return ShippingMethod::query()->create([
            'code' => $code,
            'name' => 'Ship '.$code,
            'type' => 'flat',
            'driver' => 'offline',
            'price' => $price,
            'is_enabled' => true,
            'position' => 0,
            'conditions' => ShippingMethod::emptyConditions(),
            'rate_config' => ['tiers' => []],
        ]);
    }

    protected ?float $captured = null;

    /** A gateway that records the amount it was asked to charge. */
    protected function capturingPayment(): PaymentMethod
    {
        $test = $this;
        app(PaymentGatewayRegistry::class)->register(new class($test) implements PaymentGateway
        {
            public function __construct(private MultiCurrencyMoneyIntegrityTest $test) {}

            public function driver(): string
            {
                return 'fx_capture';
            }

            public function checkoutLifecycle(): CheckoutLifecycle
            {
                return CheckoutLifecycle::OrderFirst;
            }

            public function supportsTransactionalCapture(): bool
            {
                return true;
            }

            public function capture(Order $order, array $payload = []): PaymentCaptureResult
            {
                $this->test->recordCapture((float) ($payload['capture_amount'] ?? $order->grand_total));

                return PaymentCaptureResult::paid(['txn' => 'fx-1']);
            }
        });
        $payment = $this->offlinePayment();
        $payment->update(['driver' => 'fx_capture']);

        return $payment->fresh();
    }

    public function recordCapture(float $amount): void
    {
        $this->captured = $amount;
    }

    protected function offlinePayment(): PaymentMethod
    {
        return PaymentMethod::query()->whereNull('seller_id')->where('is_enabled', true)
            ->where(fn ($q) => $q->whereNull('driver')->orWhere('driver', 'offline'))->firstOrFail();
    }

    protected function registerBuyer(string $email): Customer
    {
        $this->postJson('/api/v1/auth/logout');
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Pat Buyer', 'email' => $email,
            'password' => 'Password123', 'password_confirmation' => 'Password123',
        ])->assertOk();

        return Customer::query()->where('email', $email)->firstOrFail();
    }

    protected function giftCard(float $balance): GiftCard
    {
        $this->actingAs(Admin::query()->firstOrFail(), 'admin');
        $this->post('/admin/products', $this->withProductCategories([
            'type' => 'gift_card',
            'name' => 'FX Gift Card',
            'slug' => 'fx-gc-'.uniqid(),
            'sku' => 'FXGC-'.strtoupper(uniqid()),
            'price' => $balance,
            'is_enabled' => true,
            'gift_card' => [
                'amount_type' => 'fixed',
                'delivery_method' => 'email',
                'validity_type' => 'never',
                'allow_online_redemption' => true,
                'allow_offline_redemption' => false,
                'allow_partial_redemption' => true,
                'usage_type' => 'multiple',
                'code_length' => 12,
            ],
            'gift_card_amounts' => [
                ['value' => $balance, 'selling_price' => $balance, 'is_enabled' => true, 'position' => 0],
            ],
        ]))->assertProductSaveRedirect();
        $product = Product::query()->orderByDesc('id')->firstOrFail();
        Auth::guard('admin')->logout();

        return GiftCard::query()->create([
            'product_id' => $product->id,
            'code' => 'FX'.strtoupper(uniqid()),
            'initial_balance' => $balance,
            'current_balance' => $balance,
            'selected_amount' => $balance,
            'status' => 'active',
            'issued_at' => now(),
        ]);
    }

    protected function productShippedBy(string $sku, float $price, ShippingMethod $method): Product
    {
        $this->actingAs(Admin::query()->firstOrFail(), 'admin');
        $this->post('/admin/products', $this->withProductCategories([
            'type' => 'simple',
            'name' => $sku,
            'sku' => $sku,
            'price' => $price,
            'is_enabled' => true,
            'manage_stock' => false,
            'available_all_carriers' => false,
            'shipping_method_ids' => [$method->id],
        ]))->assertProductSaveRedirect($sku);
        Auth::guard('admin')->logout();

        return Product::query()->where('sku', $sku)->firstOrFail();
    }

    /** @param  array<string, mixed>  $extra */
    protected function checkout(string $email, ShippingMethod $shipping, array $extra = [], ?PaymentMethod $payment = null): Order
    {
        $this->postJson('/api/v1/checkout', array_merge([
            'email' => $email,
            'payment_method_id' => ($payment ?? $this->offlinePayment())->id,
            'shipping_method_id' => $shipping->id,
            'billing_address' => self::ADDRESS,
            'shipping_address' => self::ADDRESS,
        ], $extra))->assertCreated();

        return Order::query()->where('email', $email)->latest('id')->firstOrFail();
    }

    /** Shopper-currency order amount before gift card / store credit / points. */
    protected function preCredit(Order $order): float
    {
        return round((float) $order->subtotal - (float) $order->discount_total + (float) $order->tax_total
            + (float) $order->shipping_total + (float) $order->fee_total, 2);
    }

    // ---------------------------------------------------------------
    // R4: gift card, store credit and points cover their default-currency value
    // ---------------------------------------------------------------

    #[Test]
    #[DataProvider('currencies')]
    public function gift_card_smaller_than_the_cart_covers_exactly_its_default_currency_value(string $currency, float $rate): void
    {
        $card = $this->giftCard(50);
        $product = $this->product(100);
        $shipping = $this->flatShipping(10);
        $this->registerBuyer('gc-part@example.com');
        $this->shopIn($currency);

        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();
        $this->postJson('/api/v1/cart/gift-card', ['code' => $card->code])->assertOk()
            ->assertJsonPath('totals.currency', $currency);

        $order = $this->checkout('gc-part@example.com', $shipping, [], $this->capturingPayment());

        $this->assertSame($currency, $order->currency_code);
        // The shopper is charged the cart less 50 USD worth, in their currency.
        $this->assertEqualsWithDelta(60 * $rate, (float) $this->captured, 0.01);
        // 50 USD off, shown in the shopper's currency; the card loses exactly 50 USD.
        $this->assertEqualsWithDelta(50 * $rate, (float) $order->payment_details['gift_card_credit'], 0.01);
        $this->assertEqualsWithDelta($this->preCredit($order) - 50 * $rate, (float) $order->grand_total, 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $card->fresh()->current_balance, 0.001);
    }

    #[Test]
    #[DataProvider('currencies')]
    public function gift_card_larger_than_the_cart_loses_only_the_carts_default_currency_value(string $currency, float $rate): void
    {
        $card = $this->giftCard(500);
        $product = $this->product(100);
        $shipping = $this->flatShipping(10);
        $this->registerBuyer('gc-full@example.com');
        $this->shopIn($currency);

        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();
        $this->postJson('/api/v1/cart/gift-card', ['code' => $card->code])->assertOk();

        $order = $this->checkout('gc-full@example.com', $shipping);

        $this->assertEqualsWithDelta(0.0, (float) $order->grand_total, 0.001);
        // The cart is 110 USD (100 + 10 shipping): the card pays 110 USD, not 110 x rate.
        $this->assertEqualsWithDelta(110 * $rate, $this->preCredit($order), 0.01);
        $this->assertEqualsWithDelta(390.0, (float) $card->fresh()->current_balance, 0.01);
    }

    #[Test]
    #[DataProvider('currencies')]
    public function store_credit_covers_exactly_its_default_currency_value(string $currency, float $rate): void
    {
        $product = $this->product(100);
        $shipping = $this->flatShipping(10);
        $buyer = $this->registerBuyer('credit@example.com');
        app(StoreCreditService::class)->credit($buyer, 50, 'goodwill');
        $this->shopIn($currency);

        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();
        $this->assertEqualsWithDelta(50 * $rate, (float) $this->getJson('/api/v1/cart')->assertOk()
            ->json('totals.store_credit_balance'), 0.001);

        $order = $this->checkout('credit@example.com', $shipping);

        $this->assertEqualsWithDelta($this->preCredit($order) - 50 * $rate, (float) $order->grand_total, 0.01);
        $this->assertEqualsWithDelta(0.0, app(StoreCreditService::class)->balance($buyer->fresh()), 0.001);
    }

    #[Test]
    #[DataProvider('currencies')]
    public function loyalty_points_cover_exactly_their_default_currency_value(string $currency, float $rate): void
    {
        ShopSetting::put('loyalty.enabled', true);
        ShopSetting::put('loyalty.point_value', 0.1);
        $product = $this->product(100);
        $shipping = $this->flatShipping(10);
        $buyer = $this->registerBuyer('points@example.com');
        LoyaltyMovement::query()->create([
            'customer_id' => $buyer->id, 'points' => 500, 'type' => LoyaltyMovement::TYPE_ADJUST, 'reference' => 'opening',
        ]);
        $this->shopIn($currency);

        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();

        $order = $this->checkout('points@example.com', $shipping);

        // 500 points x 0.10 USD = 50 USD off, all 500 points spent, nothing more.
        $this->assertEqualsWithDelta($this->preCredit($order) - 50 * $rate, (float) $order->grand_total, 0.01);
        $this->assertSame(-500, (int) LoyaltyMovement::query()
            ->where('customer_id', $buyer->id)->where('type', LoyaltyMovement::TYPE_REDEEM)->sum('points'));
        $this->assertSame(0, app(LoyaltyService::class)->balance($buyer->fresh()));
    }

    #[Test]
    #[DataProvider('currencies')]
    public function split_shipping_checkout_applies_credits_in_the_default_currency(string $currency, float $rate): void
    {
        $card = $this->giftCard(50);
        $methodA = $this->flatShipping(10, 'fx-split-a');
        $methodB = $this->flatShipping(20, 'fx-split-b');
        $productA = $this->productShippedBy('FX-SPLIT-A', 100, $methodA);
        $productB = $this->productShippedBy('FX-SPLIT-B', 60, $methodB);

        $buyer = $this->registerBuyer('split-fx@example.com');
        app(StoreCreditService::class)->credit($buyer, 20, 'goodwill');
        $this->shopIn($currency);

        $this->postJson('/api/v1/cart', ['product_id' => $productA->id, 'qty' => 1])->assertOk();
        $this->postJson('/api/v1/cart', ['product_id' => $productB->id, 'qty' => 1])->assertOk();
        $this->postJson('/api/v1/cart/gift-card', ['code' => $card->code])->assertOk();

        $this->checkout('split-fx@example.com', $methodA);

        $orders = Order::query()->where('email', 'split-fx@example.com')->orderBy('id')->get();
        $this->assertCount(2, $orders);
        // 190 USD of goods + shipping; 50 USD card + 20 USD store credit off.
        $pre = round($orders->sum(fn (Order $o) => $this->preCredit($o)), 2);
        $this->assertEqualsWithDelta(190 * $rate, $pre, 0.02);
        $this->assertEqualsWithDelta(120 * $rate, round($orders->sum(fn (Order $o) => (float) $o->grand_total), 2), 0.02);
        $this->assertEqualsWithDelta(0.0, (float) $card->fresh()->current_balance, 0.001);
        $this->assertEqualsWithDelta(0.0, app(StoreCreditService::class)->balance($buyer->fresh()), 0.001);
    }

    // ---------------------------------------------------------------
    // R30: shipping is converted once
    // ---------------------------------------------------------------

    #[Test]
    #[DataProvider('currencies')]
    public function shipping_is_converted_once(string $currency, float $rate): void
    {
        $product = $this->product(100);
        $shipping = $this->flatShipping(10);
        $this->shopIn($currency);

        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();
        $this->assertEqualsWithDelta(10 * $rate, (float) $this->getJson('/api/v1/cart?shipping_method_id='.$shipping->id.'&country_code=US')
            ->assertOk()->json('totals.shipping'), 0.001);

        $order = $this->checkout('ship-fx@example.com', $shipping);
        $this->assertEqualsWithDelta(10 * $rate, (float) $order->shipping_total, 0.001);
        $this->assertEqualsWithDelta(110 * $rate, (float) $order->grand_total, 0.01);
    }

    // ---------------------------------------------------------------
    // R5: points earned on the default-currency value
    // ---------------------------------------------------------------

    protected function paidOrder(Customer $customer, string $number, string $currency, float $rate, float $grand): Order
    {
        return Order::createTrusted([
            'number' => $number,
            'customer_id' => $customer->id,
            'email' => $customer->email,
            'status' => 'processing',
            'currency_code' => $currency,
            'currency_rate' => $rate,
            'subtotal' => $grand,
            'tax_total' => 0,
            'shipping_total' => 0,
            'discount_total' => 0,
            'fee_total' => 0,
            'grand_total' => $grand,
            'payment_status' => 'paid',
            'amount_paid' => $grand,
            'amount_due' => 0,
            'billing_address' => ['line1' => '1 Main'],
            'shipping_address' => ['line1' => '1 Main'],
        ]);
    }

    #[Test]
    public function the_same_purchase_earns_the_same_points_in_every_currency(): void
    {
        ShopSetting::put('loyalty.enabled', true);
        ShopSetting::put('loyalty.earn_percent', 10);
        $loyalty = app(LoyaltyService::class);

        // A 100 USD purchase, paid in USD, INR and GBP.
        foreach ([['USD', 1.0], ['INR', 80.0], ['GBP', 0.25]] as [$currency, $rate]) {
            $customer = Customer::factory()->create();
            $loyalty->earn($customer, $this->paidOrder($customer, 'EARN-'.$currency, $currency, $rate, 100 * $rate));
            $this->assertSame(10, $loyalty->balance($customer), $currency);
        }
    }

    #[Test]
    public function refund_reversal_takes_back_the_points_earned_on_a_foreign_currency_order(): void
    {
        ShopSetting::put('loyalty.enabled', true);
        ShopSetting::put('loyalty.earn_percent', 10);
        $loyalty = app(LoyaltyService::class);
        $customer = Customer::factory()->create();
        $order = $this->paidOrder($customer, 'EARN-REFUND', 'INR', 80, 8000);
        $loyalty->earn($customer, $order);
        $this->assertSame(10, $loyalty->balance($customer));

        // Half refunded (in the order's currency): half the points go back.
        $order->updateTrusted(['refunded_total' => 4000]);
        $loyalty->syncOrderRefund($order->fresh());
        $this->assertSame(5, $loyalty->balance($customer));
    }

    // ---------------------------------------------------------------
    // Loyalty rounding
    // ---------------------------------------------------------------

    #[Test]
    public function points_needed_round_up_and_a_short_balance_is_refused(): void
    {
        ShopSetting::put('loyalty.enabled', true);
        ShopSetting::put('loyalty.point_value', 0.1);
        $loyalty = app(LoyaltyService::class);

        // 0.15 needs 2 points (1.5 rounded up): one point would give 0.05 away.
        $this->assertSame(2, $loyalty->pointsForAmount(0.15));
        $this->assertSame(500, $loyalty->pointsForAmount(50));
        $this->assertSame(0.3, $loyalty->valueOf(3));

        $customer = Customer::factory()->create();
        LoyaltyMovement::query()->create([
            'customer_id' => $customer->id, 'points' => 20, 'type' => LoyaltyMovement::TYPE_ADJUST, 'reference' => 'opening',
        ]);

        try {
            $loyalty->redeem($customer, 30, 'order:SHORT');
            $this->fail('Redeeming more points than the balance must be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('loyalty', $e->errors());
        }
        $this->assertSame(20, $loyalty->balance($customer));
        $this->assertFalse(LoyaltyMovement::query()->where('reference', 'order:SHORT')->exists());

        $loyalty->redeem($customer, 20, 'order:EXACT');
        $this->assertSame(0, $loyalty->balance($customer));
    }

    // ---------------------------------------------------------------
    // R6: seller earnings and withdrawals in the default currency
    // ---------------------------------------------------------------

    /** @return array{0: Seller, 1: Customer, 2: Product} */
    protected function sellerWithProduct(string $email, string $slug, float $price): array
    {
        $this->postJson('/api/v1/auth/logout');
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Owner '.$slug, 'email' => $email,
            'password' => 'Password123', 'password_confirmation' => 'Password123',
        ])->assertOk();
        $owner = Customer::query()->where('email', $email)->firstOrFail();
        $this->postJson('/api/v1/account/seller/apply', [
            'first_name' => 'Ada', 'last_name' => 'Seller',
            'shop_name' => $slug.' Shop', 'shop_slug' => $slug, 'profile_name' => $slug,
            'email' => str_replace('@', '.shop@', $email), 'phone' => '+1 555 0100',
            'contact_name' => 'Ada Seller', 'contact_phone' => '+1 555 0100',
            'address_line1' => '12 Market Street', 'city' => 'Austin', 'postal_code' => '78701',
            'country_code' => 'US', 'description' => 'Goods',
        ])->assertCreated();
        $seller = Seller::query()->where('customer_id', $owner->id)->firstOrFail();
        $this->actingAs(Admin::query()->first(), 'admin')
            ->post('/admin/multivendor/seller-requests/'.$seller->id.'/review', ['action' => 'approve'])
            ->assertRedirect();
        Auth::guard('admin')->logout();

        $this->actingAs($owner, 'customer');
        $this->postJson('/api/v1/account/seller/products', [
            'name' => 'Lamp',
            'sku' => 'sku-'.substr(md5($slug), 0, 6),
            'price' => $price,
            'stock_qty' => 20,
            'is_enabled' => true,
        ])->assertCreated();
        $product = Product::query()->where('seller_id', $seller->id)->latest('id')->firstOrFail();
        SellerProduct::query()->where('product_id', $product->id)->update([
            'approval_status' => SellerProduct::STATUS_APPROVED,
            'is_enabled' => true,
        ]);
        $product->update(['is_enabled' => true, 'available_for_order' => true, 'manage_stock' => false]);
        $seller->forceFill(['commission_rate' => 10])->save();

        return [$seller->fresh(), $owner, $product->fresh()];
    }

    #[Test]
    #[DataProvider('currencies')]
    public function seller_earnings_and_withdrawals_are_in_the_default_currency(string $currency, float $rate): void
    {
        MarketplaceSettings::save([
            'auto_approve_products' => true,
            'subscription_plans_enabled' => false,
            'earning_release_mode' => SellerEarningAvailabilityService::MODE_ON_PAYMENT,
        ]);
        [$seller, , $product] = $this->sellerWithProduct('fx-seller@example.com', 'fx-shop', 100);
        $shipping = $this->flatShipping(10);

        $this->registerBuyer('fx-buyer@example.com');
        $this->shopIn($currency);
        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();
        $order = $this->checkout('fx-buyer@example.com', $shipping);
        $this->assertSame($currency, $order->currency_code);
        $this->assertEqualsWithDelta(100 * $rate, (float) $order->subtotal, 0.01);

        $sellerOrder = SellerOrder::query()->where('seller_id', $seller->id)->firstOrFail();
        // The seller sold a 100 USD item: earnings and commission are 100 USD worth.
        $gross = (float) SellerEarning::query()->where('seller_order_id', $sellerOrder->id)->sum('gross_amount');
        $net = (float) SellerEarning::query()->where('seller_order_id', $sellerOrder->id)->sum('net_amount');
        $commission = (float) SellerEarning::query()->where('seller_order_id', $sellerOrder->id)->sum('commission_amount');
        $this->assertEqualsWithDelta(100.0, $gross, 0.01);
        $this->assertEqualsWithDelta(100.0, $net + $commission, 0.01);
        $this->assertEqualsWithDelta($net, (float) $sellerOrder->earning_total, 0.01);
        $this->assertSame('USD', $sellerOrder->earning_currency_code);
        // The buyer's side of the seller order stays in the buyer's currency.
        $this->assertSame($currency, $sellerOrder->currency_code);

        $order->updateTrusted(['payment_status' => 'paid', 'amount_paid' => $order->grand_total, 'amount_due' => 0]);
        app(SellerService::class)->markOrderPaid($order->fresh());

        $payouts = app(SellerPayoutService::class);
        $this->assertEqualsWithDelta($net, $payouts->availablePayoutAmount($seller), 0.01);
        $this->assertSame('USD', SellerLedgerEntry::query()->where('seller_id', $seller->id)
            ->where('entry_type', SellerLedgerEntry::TYPE_ORDER_EARNING)->value('currency_code'));

        try {
            $payouts->request($seller, ['amount' => $net + 1]);
            $this->fail('A payout above the default-currency earnings must be refused.');
        } catch (ValidationException) {
        }

        $withdrawal = $payouts->request($seller, ['amount' => $net]);
        $this->assertSame('USD', $withdrawal->currency_code);
        $this->assertSame('USD', $withdrawal->payoutCurrency());
        $paid = $payouts->process($withdrawal, 'pay');
        $this->assertSame(SellerWithdrawal::STATUS_PAID, $paid->status);
        $this->assertSame('USD', SellerLedgerEntry::query()->where('seller_withdrawal_id', $withdrawal->id)->value('currency_code'));
    }

    #[Test]
    public function payout_driver_sends_the_withdrawal_currency_and_refuses_a_different_one(): void
    {
        config(['services.stripe.secret' => 'sk_test_fx']);
        Http::fake(['api.stripe.com/*' => Http::response(['id' => 'tr_fx'], 200)]);
        $seller = new Seller;
        $seller->forceFill(['id' => 1, 'stripe_connect_account_id' => 'acct_fx']);
        $withdrawal = new SellerWithdrawal;
        $withdrawal->forceFill(['id' => 7, 'amount' => 90, 'currency_code' => 'USD']);

        $driver = new StripeConnectPayoutDriver;
        $this->assertSame('paid', $driver->disburse($seller, $withdrawal)['status']);
        Http::assertSent(fn ($request) => $request['currency'] === 'usd' && (int) $request['amount'] === 9000);

        // A payout config in another currency would pay 90 of the wrong unit.
        $result = $driver->disburse($seller, $withdrawal, ['currency' => 'INR']);
        $this->assertSame('failed', $result['status']);
        Http::assertSentCount(1);
    }
    #[Test]
    public function currency_columns_ship_in_schema_dumps_and_the_upgrade_patch(): void
    {
        $mysql = (string) file_get_contents(database_path('schema/mysql-schema.sql'));
        $sqlite = (string) file_get_contents(database_path('schema/sqlite-schema.sql'));
        $this->assertStringContainsString('`earning_currency_code` varchar(8) DEFAULT NULL', $mysql);
        $this->assertStringContainsString('"earning_currency_code" varchar', $sqlite);
        $this->assertMatchesRegularExpression('/seller_withdrawals`[^;]*`currency_code` varchar\(8\) DEFAULT NULL/s', $mysql);
        $this->assertMatchesRegularExpression('/CREATE TABLE "seller_withdrawals"[^;]*"currency_code" varchar/', $sqlite);

        $classes = array_map(fn ($p) => get_class($p), UpgradePatchRegistry::pending('1.0.0', '1.1.0'));
        $this->assertContains(V1_1_0_MarketplaceCurrencySchema::class, $classes);

        Schema::table('seller_orders', fn (Blueprint $t) => $t->dropColumn('earning_currency_code'));
        Schema::table('seller_withdrawals', fn (Blueprint $t) => $t->dropColumn('currency_code'));
        (new V1_1_0_MarketplaceCurrencySchema)->up();
        (new V1_1_0_MarketplaceCurrencySchema)->up();
        $this->assertTrue(Schema::hasColumn('seller_orders', 'earning_currency_code'));
        $this->assertTrue(Schema::hasColumn('seller_withdrawals', 'currency_code'));
    }
}
