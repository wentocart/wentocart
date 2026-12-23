<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Customer\Models\Customer;
use App\Domain\Marketplace\MarketplaceSettings;
use App\Domain\Marketplace\Models\Seller;
use App\Domain\Marketplace\Models\SellerDiscount;
use App\Domain\Marketplace\Models\SellerOrder;
use App\Domain\Marketplace\Models\SellerOrderItem;
use App\Domain\Marketplace\Models\SellerProduct;
use App\Domain\Marketplace\Models\SellerReturn;
use App\Domain\Marketplace\Models\SellerRole;
use App\Domain\Marketplace\Models\SellerUser;
use App\Domain\Marketplace\SellerStaffTokenSchema;
use App\Domain\Marketplace\Services\SellerReturnService;
use App\Domain\Marketplace\Services\SellerService;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Services\ShopReturnService;
use App\Domain\Promo\Models\DiscountRule;
use App\Models\Admin;
use Database\Upgrades\V1_1_0_MarketplaceAdminLocks;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;

/**
 * Second review of release/1.1.0, marketplace items: R9 (seller returns), R13 (seller gift
 * cards), R17 (seller staff on owner routes), R18 (customer data in seller order write
 * responses), R31 (admin moderation undone by sellers) and the marketplace Low items.
 */
class MarketplaceAbuseHardeningTest extends MarketplaceTestCase
{
    private string $suffix = '';

    private Customer $owner;

    private Seller $seller;

    private int $n = 0;

    private function boot(): void
    {
        $this->seed();
        $this->suffix = strtolower(substr(uniqid(), -6));
        [$this->owner, $this->seller] = $this->approvedSeller($this->suffix);
    }

    /** @return array{0: Customer, 1: Seller} */
    private function approvedSeller(string $tag): array
    {
        $email = 'mab-'.$tag.'@example.test';
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Abuse Seller',
            'email' => $email,
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ])->assertOk();
        $owner = Customer::query()->where('email', $email)->firstOrFail();
        $this->actingAs($owner, 'customer')->postJson('/api/v1/account/seller/apply', [
            'shop_name' => 'Abuse Shop '.$tag,
            'shop_slug' => 'abuse-shop-'.$tag,
            'profile_name' => 'Abuse Profile '.$tag,
            'first_name' => 'Abuse',
            'last_name' => 'Seller',
            'phone' => '555-0100',
            'email' => $email,
            'contact_name' => 'Abuse Seller',
            'contact_phone' => '555-0100',
            'address_line1' => '1 Test St',
            'city' => 'Austin',
            'postal_code' => '78701',
            'country_code' => 'US',
            'description' => 'Abuse seller',
        ])->assertSuccessful();
        $seller = Seller::query()->where('shop_slug', 'abuse-shop-'.$tag)->firstOrFail();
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

    private function asOwner(): void
    {
        $this->flushSession();
        auth('admin')->logout();
        $this->actingAs($this->owner, 'customer');
    }

    private function asAdmin(): void
    {
        $this->flushSession();
        auth('customer')->logout();
        $this->actingAs(Admin::query()->firstOrFail(), 'admin');
    }

    /**
     * A paid, shipped order with one seller line of $qty units ($unit each).
     *
     * @param  array<string, mixed>  $orderOverrides
     * @return array{0: Order, 1: OrderItem, 2: SellerOrder, 3: SellerOrderItem}
     */
    private function shippedOrder(int $qty = 2, float $unit = 50, array $orderOverrides = [], float $sliceTotal = 0): array
    {
        $this->n++;
        $lineTotal = $qty * $unit;
        $buyer = Customer::query()->firstOrCreate(
            ['email' => 'buyer-'.$this->suffix.'@example.com'],
            ['name' => 'Bea Buyer', 'password' => 'Password123']
        );
        $address = [
            'first_name' => 'Bea', 'last_name' => 'Buyer', 'line1' => '42 Secret Lane',
            'city' => 'Austin', 'postal_code' => '78701', 'country_code' => 'US', 'phone' => '555-0199',
        ];
        $order = Order::createTrusted(array_merge([
            'number' => 'MAB-'.$this->suffix.'-'.$this->n,
            'customer_id' => $buyer->id,
            'email' => $buyer->email,
            'status' => 'completed',
            'payment_status' => 'paid',
            'currency_code' => 'USD',
            'subtotal' => $lineTotal, 'tax_total' => 0, 'shipping_total' => 0, 'discount_total' => 0,
            'grand_total' => $lineTotal,
            'billing_address' => $address,
            'shipping_address' => $address,
        ], $orderOverrides));
        $item = OrderItem::query()->forceCreate([
            'order_id' => $order->id,
            'sku' => 'MAB-SKU-'.$this->n,
            'name' => 'Abuse Mug',
            'qty' => $qty,
            'unit_price' => $unit,
            'total' => $lineTotal,
        ]);
        $sliceTotal = $sliceTotal > 0 ? $sliceTotal : $lineTotal;
        $sellerOrder = SellerOrder::createTrusted([
            'seller_id' => $this->seller->id,
            'order_id' => $order->id,
            'number' => 'SO-MAB-'.$this->suffix.'-'.$this->n,
            'customer_email' => $buyer->email,
            'currency_code' => 'USD',
            'status' => 'completed',
            'payment_status' => 'paid',
            'subtotal' => $sliceTotal, 'tax_total' => 0, 'shipping_total' => 0, 'discount_total' => 0,
            'commission_total' => 0, 'earning_total' => $sliceTotal, 'grand_total' => $sliceTotal,
            'billing_address' => $address,
            'shipping_address' => $address,
        ]);
        $sellerItem = SellerOrderItem::query()->create([
            'seller_order_id' => $sellerOrder->id,
            'order_item_id' => $item->id,
            'sku' => $item->sku,
            'name' => $item->name,
            'qty' => $qty,
            'unit_price' => $unit,
            'total' => $lineTotal,
        ]);

        return [$order, $item, $sellerOrder, $sellerItem];
    }

    private function sellerReturnFails(Order $order, SellerOrder $sellerOrder, array $lines): bool
    {
        try {
            app(SellerReturnService::class)->requestReturn(
                Customer::query()->findOrFail($order->customer_id),
                $order->fresh(),
                $sellerOrder->fresh(),
                $lines,
                ['reason' => 'test'],
            );
        } catch (ValidationException) {
            return true;
        }

        return false;
    }

    // ---- R9: seller returns ------------------------------------------------

    #[Test]
    public function duplicate_seller_return_lines_cannot_claim_more_than_was_bought(): void
    {
        $this->boot();
        [$order, , $sellerOrder, $sellerItem] = $this->shippedOrder(2);

        $this->assertTrue($this->sellerReturnFails($order, $sellerOrder, [
            ['seller_order_item_id' => $sellerItem->id, 'qty' => 2],
            ['seller_order_item_id' => $sellerItem->id, 'qty' => 2],
        ]), 'Two lines of 2 for a 2-unit item must be refused.');
        $this->assertSame(0, SellerReturn::query()->where('seller_order_id', $sellerOrder->id)->count());

        // Two lines that add up to what was bought are merged into one line.
        app(SellerReturnService::class)->requestReturn(
            Customer::query()->findOrFail($order->customer_id), $order->fresh(), $sellerOrder->fresh(),
            [['seller_order_item_id' => $sellerItem->id, 'qty' => 1], ['seller_order_item_id' => $sellerItem->id, 'qty' => 1]],
            ['reason' => 'test'],
        );
        $row = SellerReturn::query()->where('seller_order_id', $sellerOrder->id)->with('items')->firstOrFail();
        $this->assertCount(1, $row->items);
        $this->assertSame(2, (int) $row->items->first()->qty);
    }

    #[Test]
    public function a_unit_returned_on_the_core_flow_cannot_be_returned_again_on_the_seller_flow(): void
    {
        $this->boot();
        [$order, $item, $sellerOrder, $sellerItem] = $this->shippedOrder(3);
        $customer = Customer::query()->findOrFail($order->customer_id);

        // Core return of two of the three units, refunded.
        $core = app(ShopReturnService::class)->request($customer, $order->fresh(), [
            ['order_item_id' => $item->id, 'qty' => 2],
        ], ['reason' => 'test']);
        app(ShopReturnService::class)->approve($core);
        app(ShopReturnService::class)->refund($core->fresh());
        $this->assertSame(100.0, (float) $order->fresh()->refunded_total);

        $this->assertTrue($this->sellerReturnFails($order, $sellerOrder, [
            ['seller_order_item_id' => $sellerItem->id, 'qty' => 2],
        ]), 'The seller flow must see the units already returned on the core flow.');
        // The one unit nobody returned yet can still be returned.
        $this->assertFalse($this->sellerReturnFails($order, $sellerOrder, [
            ['seller_order_item_id' => $sellerItem->id, 'qty' => 1],
        ]));
    }

    #[Test]
    public function an_open_seller_return_holds_its_units_against_the_core_flow(): void
    {
        $this->boot();
        [$order, $item, $sellerOrder, $sellerItem] = $this->shippedOrder(2);
        $customer = Customer::query()->findOrFail($order->customer_id);

        app(SellerReturnService::class)->requestReturn($customer, $order->fresh(), $sellerOrder->fresh(), [
            ['seller_order_item_id' => $sellerItem->id, 'qty' => 2],
        ], ['reason' => 'test']);

        $this->expectException(ValidationException::class);
        app(ShopReturnService::class)->request($customer, $order->fresh(), [
            ['order_item_id' => $item->id, 'qty' => 1],
        ], ['reason' => 'test']);
    }

    #[Test]
    public function seller_return_refund_is_capped_at_the_seller_slice(): void
    {
        $this->boot();
        // Parent order of 300 (two other sellers' goods too); this seller's slice is 100.
        [$order, , $sellerOrder, $sellerItem] = $this->shippedOrder(2, 50, ['subtotal' => 300, 'grand_total' => 300]);

        $return = SellerReturn::query()->create([
            'order_id' => $order->id,
            'seller_order_id' => $sellerOrder->id,
            'seller_id' => $this->seller->id,
            'customer_id' => $order->customer_id,
            'number' => 'RTN-MAB-'.$this->suffix,
            'status' => SellerReturn::STATUS_APPROVED,
            'reason' => 'test',
            'refund_subtotal' => 250,
            'refund_tax' => 0,
            'refund_total' => 250,
            'commission_reversed' => 0,
            'seller_net_reversed' => 0,
            'restock' => false,
            'requested_at' => now(),
            'approved_at' => now(),
        ]);
        $return->items()->create([
            'seller_order_item_id' => $sellerItem->id,
            'order_item_id' => $sellerItem->order_item_id,
            'qty' => 1,
            'unit_price' => 50,
            'line_total' => 50,
            'tax_amount' => 0,
            'gross_amount' => 50,
            'commission_amount' => 0,
            'net_amount' => 50,
        ]);

        app(SellerReturnService::class)->refund($return, $this->seller);

        $this->assertSame(100.0, (float) $order->fresh()->refunded_total, 'Refund must not exceed the seller slice.');
        $this->assertSame(100.0, (float) $return->fresh()->refund_total);
    }

    // ---- R13: seller gift cards -----------------------------------------

    #[Test]
    public function sellers_cannot_create_edit_or_import_gift_cards(): void
    {
        $this->boot();
        $this->asOwner();

        $types = collect($this->getJson('/api/v1/account/seller/options')->assertOk()->json('product_types'))->pluck('value');
        $this->assertNotContains('gift_card', $types->all());

        $this->postJson('/api/v1/account/seller/products', [
            'type' => 'gift_card',
            'name' => 'Free money',
            'sku' => 'gc-'.$this->suffix,
            'price' => 0,
            'gift_card' => ['amount_type' => 'fixed'],
            'gift_card_amounts' => [['value' => 500, 'selling_price' => 0, 'is_enabled' => true]],
        ])->assertStatus(422);
        $this->assertFalse(Product::query()->where('seller_id', $this->seller->id)->where('type', 'gift_card')->exists());

        // A gift card the seller already had (created before the fix) can no longer be edited.
        $legacy = Product::query()->forceCreate([
            'type' => 'gift_card',
            'sku' => 'LEGACY-GC-'.$this->suffix,
            'seller_id' => $this->seller->id,
            'price' => 0,
            'is_enabled' => false,
        ]);
        $this->patchJson('/api/v1/account/seller/products/'.$legacy->id, [
            'name' => 'Legacy card',
            'price' => 0,
            'gift_card_amounts' => [['value' => 1000, 'selling_price' => 0, 'is_enabled' => true]],
        ])->assertStatus(422);

        try {
            app(SellerService::class)->importProductsCsv($this->seller->fresh(), "sku;name;type;price\nGC-CSV-1;Card;gift_card;0\n");
            $this->fail('CSV import of a gift card must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Gift cards', json_encode($e->errors()));
        }
        $this->assertFalse(Product::query()->where('sku', 'like', '%GC-CSV-1%')->exists());
    }

    // ---- R17: seller staff on owner routes ------------------------------

    /** @return array{0: SellerUser, 1: string} */
    private function staffWithAllPermissions(string $email = '', string $password = 'Staff-Pass-123'): array
    {
        SellerStaffTokenSchema::ensure();
        $role = SellerRole::query()->firstOrCreate(
            ['seller_id' => $this->seller->id, 'name' => 'Bookkeeper'],
            ['permission_type' => SellerRole::TYPE_ALL, 'permissions' => []],
        );
        $user = SellerUser::query()->create([
            'seller_id' => $this->seller->id,
            'role_id' => $role->id,
            'name' => 'Staff',
            'email' => $email !== '' ? $email : 'staff-'.$this->suffix.'@example.test',
            'password' => $password,
            'is_enabled' => true,
        ]);
        $token = (string) $this->postJson('/api/v1/seller/login', [
            'email' => $user->email,
            'password' => $password,
        ])->assertOk()->json('token');

        return [$user, $token];
    }

    #[Test]
    public function seller_staff_cannot_change_payout_details_or_move_money(): void
    {
        $this->boot();
        [, $token] = $this->staffWithAllPermissions();
        // The staff member's own (non-seller) customer session plus their staff Bearer token.
        $staffCustomer = Customer::query()->create([
            'name' => 'Staff Person', 'email' => 'staff-customer-'.$this->suffix.'@example.test', 'password' => 'Password123',
        ]);
        [, , $sellerOrder] = $this->shippedOrder(1);
        $method = $this->seller->paymentMethods()->create(['name' => 'Bank', 'type' => 'bank', 'is_enabled' => true]);

        $this->flushSession();
        $this->actingAs($staffCustomer, 'customer');
        $headers = ['Authorization' => 'Bearer '.$token];

        // Staff keep what their role allows.
        $this->getJson('/api/v1/account/seller/orders', $headers)->assertOk();

        $this->postJson('/api/v1/account/seller/payments', ['name' => 'Mine', 'type' => 'bank', 'details' => 'IBAN-EVIL'], $headers)->assertForbidden();
        $this->patchJson('/api/v1/account/seller/payments/'.$method->id, ['name' => 'Mine', 'type' => 'bank'], $headers)->assertForbidden();
        $this->deleteJson('/api/v1/account/seller/payments/'.$method->id, [], $headers)->assertForbidden();
        $this->postJson('/api/v1/account/seller/payouts', ['amount' => 10], $headers)->assertForbidden();
        $this->postJson('/api/v1/account/seller/orders/'.$sellerOrder->id.'/request-payment', [], $headers)->assertForbidden();

        $this->assertSame(1, $this->seller->paymentMethods()->count());
        $this->assertSame('Bank', $method->fresh()->name);
    }

    // ---- R18: customer data in seller order write responses ---------------

    #[Test]
    public function seller_order_write_responses_hide_the_customer_when_customers_are_hidden(): void
    {
        $this->boot();
        MarketplaceSettings::save(['can_view_customers' => false]);
        $this->asOwner();
        $email = 'buyer-'.$this->suffix.'@example.com';

        [, , $statusOrder] = $this->shippedOrder(1);
        $statusOrder->updateTrusted(['status' => 'pending']);
        $body = $this->patchJson('/api/v1/account/seller/orders/'.$statusOrder->id, ['status' => 'processing'])->assertOk()->getContent();
        $this->assertStringNotContainsString('42 Secret Lane', $body, 'status update');
        $this->assertStringNotContainsString($email, $body, 'status update');

        [, , $cancelOrder, $cancelItem] = $this->shippedOrder(2);
        $cancelOrder->updateTrusted(['status' => 'processing']);
        $body = $this->postJson('/api/v1/account/seller/orders/'.$cancelOrder->id.'/cancel-items', [
            'items' => [['seller_order_item_id' => $cancelItem->id, 'qty' => 1]],
        ])->assertOk()->getContent();
        $this->assertStringNotContainsString('42 Secret Lane', $body, 'cancel-items');
        $this->assertStringNotContainsString($email, $body, 'cancel-items');

        [, , $shipOrder] = $this->shippedOrder(1);
        $shipOrder->updateTrusted(['status' => 'processing']);
        foreach (['shipments', 'schedule-pickup'] as $i => $path) {
            if ($i === 1) {
                [, , $shipOrder] = $this->shippedOrder(1);
                $shipOrder->updateTrusted(['status' => 'processing']);
            }
            $body = $this->postJson('/api/v1/account/seller/orders/'.$shipOrder->id.'/'.$path, ['tracking_number' => 'TRK-'.$i])
                ->assertCreated()->getContent();
            $this->assertStringNotContainsString('42 Secret Lane', $body, $path);
            $this->assertStringNotContainsString($email, $body, $path);
        }

        // Model-level safety net: a raw seller order never serialises the shopper's contact data.
        $raw = json_encode($statusOrder->fresh()->toArray());
        $this->assertStringNotContainsString('42 Secret Lane', $raw);
        $this->assertStringNotContainsString($email, $raw);
        $this->assertStringContainsString($email, json_encode($statusOrder->fresh()->withCustomerData()->toArray()));

        // Setting on: the seller still sees them.
        MarketplaceSettings::save(['can_view_customers' => true]);
        $this->assertStringContainsString(
            '42 Secret Lane',
            $this->patchJson('/api/v1/account/seller/orders/'.$statusOrder->id, ['status' => 'pending'])->assertOk()->getContent()
        );
    }

    // ---- R31: admin moderation locks ---------------------------------------

    private function approvedListing(): Product
    {
        $this->asOwner();
        $this->postJson('/api/v1/account/seller/products', [
            'name' => 'Lock Mug',
            'sku' => 'lock-'.$this->suffix.'-'.(++$this->n),
            'price' => 25,
            'stock_qty' => 10,
            'is_enabled' => true,
        ])->assertCreated();
        $product = Product::query()->where('seller_id', $this->seller->id)->latest('id')->firstOrFail();
        SellerProduct::query()->where('product_id', $product->id)->update([
            'approval_status' => SellerProduct::STATUS_APPROVED,
            'is_enabled' => true,
        ]);
        $product->update(['is_enabled' => true]);

        return $product->fresh();
    }

    #[Test]
    public function a_listing_an_admin_disabled_stays_disabled(): void
    {
        $this->boot();
        MarketplaceSettings::save(['auto_approve_products' => true]);
        $product = $this->approvedListing();
        $listing = SellerProduct::query()->where('product_id', $product->id)->firstOrFail();

        $this->asAdmin();
        $this->post('/admin/multivendor/bulk', ['screen' => 'products', 'action' => 'disable', 'ids' => [$listing->id]])->assertRedirect();
        $this->assertFalse((bool) $product->fresh()->is_enabled);

        $this->asOwner();
        $this->postJson('/api/v1/account/seller/products/bulk-status', ['ids' => [$product->id], 'enabled' => true])->assertOk();
        $this->assertFalse((bool) $product->fresh()->is_enabled, 'bulk-status must not undo the admin');
        $this->patchJson('/api/v1/account/seller/products/'.$product->id, [
            'name' => 'Lock Mug again', 'price' => 25, 'stock_qty' => 10, 'is_enabled' => true,
        ])->assertOk();
        $this->assertFalse((bool) $product->fresh()->is_enabled, 'an edit must not undo the admin');

        // The admin can enable it again.
        $this->asAdmin();
        $this->post('/admin/multivendor/bulk', ['screen' => 'products', 'action' => 'enable', 'ids' => [$listing->id]])->assertRedirect();
        $this->assertTrue((bool) $product->fresh()->is_enabled);
    }

    #[Test]
    public function a_shop_an_admin_hid_stays_hidden(): void
    {
        $this->boot();
        app(SellerService::class)->setShopVisible($this->seller->fresh(), false);

        $this->asOwner();
        $this->patchJson('/api/v1/account/seller/shop', [
            'shop_name' => $this->seller->shop_name,
            'shop_slug' => $this->seller->shop_slug,
            'address_line1' => '1 Test St',
            'city' => 'Austin',
            'postal_code' => '78701',
            'country_code' => 'US',
            'is_active' => true,
        ])->assertOk();

        $this->assertFalse((bool) $this->seller->fresh()->is_active);
    }

    #[Test]
    public function a_discount_an_admin_disabled_stays_disabled(): void
    {
        $this->boot();
        $this->asOwner();
        $id = (int) $this->postJson('/api/v1/account/seller/discounts', [
            'name' => 'Ten off', 'apply_as' => 'catalog', 'action' => 'percent', 'value' => 10, 'is_enabled' => true,
        ])->assertCreated()->json('discount.id');

        $this->asAdmin();
        $this->post('/admin/multivendor/bulk', ['screen' => 'discounts', 'action' => 'disable', 'ids' => [$id]])->assertRedirect();

        $this->asOwner();
        $this->patchJson('/api/v1/account/seller/discounts/'.$id, [
            'name' => 'Ten off', 'apply_as' => 'catalog', 'action' => 'percent', 'value' => 10, 'is_enabled' => true,
        ])->assertOk();

        $row = SellerDiscount::query()->findOrFail($id);
        $this->assertFalse((bool) $row->is_enabled);
        $this->assertFalse((bool) DiscountRule::query()->findOrFail($row->discount_rule_id)->is_enabled);
    }

    #[Test]
    public function image_changes_send_an_approved_listing_back_to_review(): void
    {
        $this->boot();
        MarketplaceSettings::save(['auto_approve_products' => false]);
        $product = $this->approvedListing();
        $a = ProductImage::query()->create(['product_id' => $product->id, 'path' => 'p/a.png', 'position' => 0]);
        $b = ProductImage::query()->create(['product_id' => $product->id, 'path' => 'p/b.png', 'position' => 1]);

        $this->patchJson('/api/v1/account/seller/products/'.$product->id.'/images/order', [
            'image_order' => [$b->id, $a->id],
        ])->assertOk();

        $listing = SellerProduct::query()->where('product_id', $product->id)->firstOrFail();
        $this->assertSame(SellerProduct::STATUS_PENDING, $listing->approval_status);
        $this->assertFalse((bool) $product->fresh()->is_enabled);
    }

    #[Test]
    public function admin_lock_columns_ship_in_schema_dumps_and_upgrade_patch(): void
    {
        $this->seed();
        $mysql = (string) file_get_contents(database_path('schema/mysql-schema.sql'));
        $sqlite = (string) file_get_contents(database_path('schema/sqlite-schema.sql'));
        $this->assertSame(3, substr_count($mysql, '`admin_locked` tinyint(1) NOT NULL DEFAULT 0'));
        $this->assertSame(3, substr_count($sqlite, '"admin_locked" tinyint(1) not null default \'0\''));

        foreach (V1_1_0_MarketplaceAdminLocks::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('admin_locked'));
        }
        (new V1_1_0_MarketplaceAdminLocks)->up();
        (new V1_1_0_MarketplaceAdminLocks)->up();
        foreach (V1_1_0_MarketplaceAdminLocks::TABLES as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'admin_locked'), $table);
        }
    }

    // ---- Low ------------------------------------------------------------

    #[Test]
    public function seller_coupon_codes_cannot_take_a_store_code(): void
    {
        $this->boot();
        DiscountRule::query()->create([
            'name' => 'Store welcome', 'apply_as' => 'coupon', 'code' => 'WELCOME10', 'action' => 'percent',
            'value' => 10, 'priority' => 100, 'is_enabled' => true,
        ]);

        $this->asOwner();
        $this->postJson('/api/v1/account/seller/discounts', [
            'name' => 'Mine', 'code' => 'welcome10', 'apply_as' => 'coupon', 'action' => 'percent', 'value' => 90,
        ])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->assertSame(1, DiscountRule::query()->whereRaw('UPPER(code) = ?', ['WELCOME10'])->count());
    }

    #[Test]
    public function staff_login_is_unambiguous_and_a_new_password_ends_staff_sessions(): void
    {
        $this->boot();
        [$user, $token] = $this->staffWithAllPermissions('shared-'.$this->suffix.'@example.test', 'Staff-Pass-A1');

        // Another shop cannot add the same email.
        [$ownerB, $sellerB] = $this->approvedSeller($this->suffix.'b');
        $roleB = SellerRole::query()->create(['seller_id' => $sellerB->id, 'name' => 'All', 'permission_type' => 'all']);
        $this->flushSession();
        $this->actingAs($ownerB, 'customer');
        $this->postJson('/api/v1/account/seller/users', [
            'name' => 'Dup', 'email' => $user->email, 'password' => 'Staff-Pass-B1', 'role_id' => $roleB->id,
        ])->assertStatus(422);

        // Older data may still hold the email twice: the password picks the account, never "the first row".
        SellerUser::query()->create([
            'seller_id' => $sellerB->id, 'role_id' => $roleB->id, 'name' => 'Legacy',
            'email' => $user->email, 'password' => 'Staff-Pass-B1', 'is_enabled' => true,
        ]);
        $this->flushSession();
        auth('customer')->logout();
        $this->postJson('/api/v1/seller/login', ['email' => $user->email, 'password' => 'Staff-Pass-B1'])
            ->assertOk()->assertJsonPath('user.sellerId', (int) $sellerB->id);

        // Password change revokes the old staff token.
        $this->getJson('/api/v1/seller/me', ['Authorization' => 'Bearer '.$token])->assertOk();
        $this->actingAs($this->owner, 'customer');
        $this->putJson('/api/v1/account/seller/users/'.$user->id, [
            'name' => 'Staff', 'email' => $user->email, 'password' => 'Staff-Pass-A2', 'role_id' => $user->role_id,
        ])->assertOk();
        $this->flushSession();
        auth('customer')->logout();
        $this->getJson('/api/v1/seller/me', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
    }

    #[Test]
    public function seller_bookings_show_the_line_price_not_the_order_total(): void
    {
        $this->boot();
        [$order, $item] = $this->shippedOrder(1, 40, ['subtotal' => 900, 'grand_total' => 900]);
        $item->forceFill(['booking_date' => now()->addDay()->toDateString()])->save();

        $this->asOwner();
        $rows = $this->getJson('/api/v1/account/seller/bookings')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame(40.0, (float) $rows[0]['price']);
        $this->assertSame((int) $order->id, (int) $rows[0]['orderId']);
    }

    #[Test]
    public function seller_order_list_cannot_sort_by_hidden_customer_email(): void
    {
        $this->boot();
        [, , $first] = $this->shippedOrder(1);
        [, , $second] = $this->shippedOrder(1);
        $first->updateTrusted(['customer_email' => 'zed@example.com']);
        $second->updateTrusted(['customer_email' => 'amy@example.com']);
        MarketplaceSettings::save(['can_view_customers' => false]);

        $this->asOwner();
        $ids = collect($this->getJson('/api/v1/account/seller/orders?sort=customer&dir=asc')->assertOk()->json('orders.data'))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame([(int) $first->id, (int) $second->id], $ids);
    }
}
