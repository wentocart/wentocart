<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\Product;
use App\Domain\Customer\Models\Customer;
use App\Domain\Marketplace\Models\Seller;
use App\Domain\Marketplace\Models\SellerProduct;
use App\Domain\Order\Models\Order;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Security\ShopperPayload;
use App\Domain\Settings\ShopSetting;
use App\Domain\Store\StoreContext;

/**
 * Security: shopper-facing cart and order JSON must never carry gateway credentials,
 * seller payout/KYC data, cost prices or marketplace commission figures.
 */
class ShopperPayloadSecretsTest extends MarketplaceTestCase
{
    private const GATEWAY_SECRET = 'LIVE-GATEWAY-SECRET-123';

    private const BANK_ACCOUNT = '987654321000';

    private function sellerWithSecrets(): Seller
    {
        $customer = Customer::createTrusted([
            'name' => 'Secret Seller',
            'email' => 'secret-seller@seller.test',
            'password' => bcrypt('password123'),
        ]);
        $seller = Seller::query()->create([
            'customer_id' => $customer->id,
            'first_name' => 'Secret',
            'last_name' => 'Seller',
            'shop_name' => 'Secret Shop',
            'shop_slug' => 'secret-shop',
            'profile_name' => 'Secret Shop',
            'email' => $customer->email,
            'phone' => '+1 555 0199',
            'contact_name' => 'Secret Seller',
            'contact_phone' => '+1 555 0199',
            'address_line1' => '1 Secret St',
            'city' => 'Austin',
            'postal_code' => '78701',
            'country_code' => 'US',
            'status' => Seller::STATUS_APPROVED,
            'is_active' => true,
            'commission_rate' => 10,
        ]);
        $seller->forceFill([
            'payout_bank_account' => self::BANK_ACCOUNT,
            'payout_bank_ifsc' => 'SECRETIFSC01',
            'payout_upi_id' => 'secret@upi',
            'tax_id' => 'TAX-SECRET-77',
            'review_note' => 'internal moderation note',
        ])->save();

        return $seller;
    }

    private function sellerProduct(Seller $seller): Product
    {
        $product = Product::query()->where('is_enabled', true)->where('type', 'simple')->firstOrFail();
        Product::query()->whereKey($product->id)->update([
            'seller_id' => $seller->id,
            'cost_price' => 4.56,
            'manage_stock' => false,
        ]);

        SellerProduct::query()->create([
            'seller_id' => $seller->id,
            'product_id' => $product->id,
            'sku' => (string) $product->sku,
            'name' => 'Secret product',
            'price' => 10,
            'stock_qty' => 50,
            'approval_status' => SellerProduct::STATUS_APPROVED,
            'is_enabled' => true,
        ]);

        return $product->fresh();
    }

    private function assertNoSecrets(string $json): void
    {
        $this->assertStringNotContainsString(self::GATEWAY_SECRET, $json);
        $this->assertStringNotContainsString(self::BANK_ACCOUNT, $json);
        $this->assertStringNotContainsString('SECRETIFSC01', $json);
        $this->assertStringNotContainsString('secret@upi', $json);
        $this->assertStringNotContainsString('TAX-SECRET-77', $json);
        $this->assertStringNotContainsString('internal moderation note', $json);
        $this->assertStringNotContainsString('"cost_price"', $json);
        $this->assertStringNotContainsString('"config"', $json);
    }

    public function test_guest_cart_does_not_expose_seller_payout_data_or_cost_price(): void
    {
        $this->seed();
        ShopSetting::put('api.require_storefront_key', false);
        $seller = $this->sellerWithSecrets();
        $product = $this->sellerProduct($seller);

        $token = (string) $this->postJson('/api/v1/store/cart-tokens', [])->assertCreated()->json('cartToken');
        $add = $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/store/add-product-in-cart', ['productId' => (int) $product->id, 'quantity' => 1]);
        $this->assertSame(200, $add->status(), (string) $add->getContent());

        $cart = $this->withHeader('X-Cart-Token', $token)->getJson('/api/v1/cart')->assertOk();
        $this->assertNoSecrets($cart->getContent());
        // The public shop card is still there for the storefront.
        $this->assertStringContainsString('Secret Shop', $cart->getContent());
    }

    public function test_order_endpoints_do_not_expose_gateway_config_or_seller_finances(): void
    {
        $this->seed();
        $seller = $this->sellerWithSecrets();
        $product = $this->sellerProduct($seller);
        $method = PaymentMethod::query()->create([
            'code' => 'paypal-secret-test',
            'name' => 'PayPal',
            'driver' => 'paypal',
            'is_enabled' => true,
            'config' => ['client_id' => 'cid', 'secret' => self::GATEWAY_SECRET, 'key_secret' => self::GATEWAY_SECRET],
        ]);
        $customer = Customer::createTrusted([
            'name' => 'Buyer',
            'email' => 'buyer-secrets@example.test',
            'password' => bcrypt('password123'),
        ]);
        $address = ['first_name' => 'B', 'last_name' => 'Uyer', 'address1' => '1 St', 'city' => 'Austin', 'postcode' => '78701', 'country_code' => 'US'];
        $order = Order::query()->forceCreate([
            'number' => 'SEC-'.strtoupper(substr(uniqid(), -6)),
            'email' => $customer->email,
            'currency_code' => 'USD',
            'billing_address' => $address,
            'shipping_address' => $address,
            'customer_id' => $customer->id,
            'payment_method_id' => $method->id,
            'store_id' => app(StoreContext::class)->requireId(),
            'status' => 'pending',
            'subtotal' => 10,
            'grand_total' => 10,
        ]);
        $order->items()->forceCreate([
            'product_id' => $product->id,
            'sku' => (string) $product->sku,
            'name' => 'Secret product',
            'qty' => 1,
            'unit_price' => 10,
            'total' => 10,
        ]);

        $this->actingAs($customer, 'customer');
        $detail = $this->getJson('/api/v1/account/orders/'.$order->number)->assertOk();
        $this->assertNoSecrets($detail->getContent());
        $this->assertSame('PayPal', $detail->json('order.payment_method.name'));

        $list = $this->getJson('/api/v1/account/orders')->assertOk();
        $this->assertNoSecrets($list->getContent());

        $thanks = $this->getJson('/api/v1/checkout/thanks/'.$order->number)->assertOk();
        $this->assertNoSecrets($thanks->getContent());
    }

    public function test_cleaner_keeps_download_tokens_and_trims_nested_sellers(): void
    {
        $clean = ShopperPayload::clean([
            'items' => [[
                'downloads' => [['token' => 'dl-abc', 'available' => true]],
                'product' => ['id' => 1, 'cost_price' => 3, 'seller' => ['id' => 9, 'shop_name' => 'S', 'payout_bank_account' => 'x', 'email' => 'private@x']],
            ]],
            'payment_method' => ['id' => 2, 'name' => 'Card', 'config' => ['secret' => 'x']],
        ]);

        $this->assertSame('dl-abc', $clean['items'][0]['downloads'][0]['token']);
        $this->assertSame(['id' => 9, 'shop_name' => 'S'], $clean['items'][0]['product']['seller']);
        $this->assertArrayNotHasKey('cost_price', $clean['items'][0]['product']);
        $this->assertSame(['id' => 2, 'name' => 'Card'], $clean['payment_method']);
    }
}
