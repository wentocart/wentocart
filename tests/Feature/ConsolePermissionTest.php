<?php

namespace Tests\Feature;

use App\Domain\Auth\Models\Permission;
use App\Domain\Auth\Models\Role;
use App\Domain\Customer\Models\Customer;
use App\Domain\Marketplace\Models\Seller;
use App\Domain\Marketplace\Models\SellerWithdrawal;
use App\Http\Middleware\EnsureConsolePermission;
use App\Models\Admin;
use Illuminate\Support\Facades\Hash;

/**
 * Security: the Admin REST console must enforce staff permissions like the web admin.
 */
class ConsolePermissionTest extends MarketplaceTestCase
{
    private function staff(array $permissionSlugs = []): Admin
    {
        $suffix = strtolower(substr(uniqid(), -6));
        $admin = Admin::query()->forceCreate([
            'name' => 'Staff '.$suffix,
            'email' => 'staff-'.$suffix.'@example.test',
            'password' => Hash::make('StaffPass1!'),
            'is_enabled' => true,
        ]);
        if ($permissionSlugs !== []) {
            $role = Role::query()->forceCreate(['slug' => 'role-'.$suffix, 'name' => 'Role '.$suffix]);
            $ids = collect($permissionSlugs)->map(fn (string $slug) => Permission::query()->firstOrCreate(
                ['slug' => $slug],
                ['name' => $slug, 'group' => 'test'],
            )->id)->all();
            $role->permissions()->sync($ids);
            $admin->roles()->sync([$role->id]);
        }

        return $admin->fresh();
    }

    private function requestedPayout(): SellerWithdrawal
    {
        $suffix = strtolower(substr(uniqid(), -6));
        $customer = Customer::query()->forceCreate([
            'name' => 'Seller '.$suffix,
            'email' => 'perm-'.$suffix.'@example.test',
            'password' => Hash::make('Password123'),
        ]);
        $this->actingAs($customer, 'customer')->postJson('/api/v1/account/seller/apply', [
            'shop_name' => 'Perm Shop '.$suffix,
            'shop_slug' => 'perm-shop-'.$suffix,
            'profile_name' => 'Perm Profile '.$suffix,
            'first_name' => 'Perm',
            'last_name' => 'Seller',
            'phone' => '555-0100',
            'email' => 'perm-'.$suffix.'@example.test',
            'contact_name' => 'Perm Seller',
            'contact_phone' => '555-0100',
            'address_line1' => '1 Test St',
            'city' => 'Austin',
            'postal_code' => '78701',
            'country_code' => 'US',
            'description' => 'Permission test seller',
        ])->assertSuccessful();
        $this->flushSession();
        auth('customer')->logout();
        $seller = Seller::query()->where('shop_slug', 'perm-shop-'.$suffix)->firstOrFail();

        return SellerWithdrawal::createTrusted([
            'seller_id' => $seller->id,
            'amount' => 25,
            'status' => SellerWithdrawal::STATUS_REQUESTED,
            'note' => 'Permission test payout',
        ]);
    }

    public function test_staff_without_permission_cannot_process_payouts(): void
    {
        $this->seed();
        $payout = $this->requestedPayout();
        $staff = $this->staff();

        foreach (['pay', 'reject'] as $action) {
            $this->actingAs($staff, 'admin')
                ->postJson('/api/v1/console/marketplace/payouts/'.$payout->id.'/process', ['action' => $action])
                ->assertForbidden();
        }
        $this->assertSame(SellerWithdrawal::STATUS_REQUESTED, $payout->fresh()->status);
    }

    public function test_staff_without_permission_is_refused_through_a_bearer_token(): void
    {
        $this->seed();
        $payout = $this->requestedPayout();
        $staff = $this->staff();
        $token = $staff->createToken('perm-test', ['admin:graphql', 'role:admin'])->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/console/marketplace/payouts/'.$payout->id.'/process', ['action' => 'pay'])
            ->assertForbidden();
        $this->assertSame(SellerWithdrawal::STATUS_REQUESTED, $payout->fresh()->status);
    }

    public function test_staff_with_payout_permission_can_process_payouts(): void
    {
        $this->seed();
        $payout = $this->requestedPayout();
        $staff = $this->staff(['multivendor.payouts']);

        $this->actingAs($staff, 'admin')
            ->postJson('/api/v1/console/marketplace/payouts/'.$payout->id.'/process', ['action' => 'review'])
            ->assertOk();
        $this->assertSame(SellerWithdrawal::STATUS_UNDER_REVIEW, $payout->fresh()->status);

        // Payout permission does not open other areas.
        $this->actingAs($staff, 'admin')->getJson('/api/v1/console/customers')->assertForbidden();
        $this->actingAs($staff, 'admin')->getJson('/api/v1/console/settings/users')->assertForbidden();
    }

    public function test_staff_can_still_use_self_service_routes(): void
    {
        $this->seed();
        $staff = $this->staff();

        $this->actingAs($staff, 'admin')->getJson('/api/v1/console/get')->assertOk();
    }

    public function test_super_admin_keeps_full_access(): void
    {
        $this->seed();
        $admin = Admin::query()->firstOrFail();
        $this->assertTrue($admin->isSuperAdmin());

        $this->actingAs($admin, 'admin')->getJson('/api/v1/console/settings/users')->assertOk();
        $this->actingAs($admin, 'admin')->getJson('/api/v1/console/customers')->assertOk();
    }

    public function test_every_authenticated_console_route_is_mapped_or_super_admin_only(): void
    {
        $this->assertNull(EnsureConsolePermission::requiredFor('api/v1/console/get'));
        $this->assertSame(['multivendor.payouts'], EnsureConsolePermission::requiredFor('api/v1/console/marketplace/payouts/5/process'));
        $this->assertSame('super', EnsureConsolePermission::requiredFor('api/v1/console/settings/users/3'));
        $this->assertSame('super', EnsureConsolePermission::requiredFor('api/v1/console/some-new-area'));
        $this->assertSame(['taxes.manage'], EnsureConsolePermission::requiredFor('api/v1/console/settings/tax-rates'));
        $this->assertSame(['orders.manage'], EnsureConsolePermission::requiredFor('api/v1/console/customers/7/order-composer/drafts'));
    }

    public function test_scoped_token_of_a_super_admin_stays_within_its_scope(): void
    {
        $this->seed();
        $admin = Admin::query()->firstOrFail();
        $this->assertTrue($admin->isSuperAdmin());
        $token = $admin->createToken('pim-vendor', [
            'admin:graphql', 'role:admin', 'acl:custom', 'perm:catalog.products',
        ])->plainTextToken;
        $bearer = ['Authorization' => 'Bearer '.$token];

        $this->withHeaders($bearer)->getJson('/api/v1/console/products')
            ->assertStatus(200);
        $this->withHeaders($bearer)->getJson('/api/v1/console/customers')->assertForbidden();
        $this->withHeaders($bearer)->getJson('/api/v1/console/settings/users')->assertForbidden();
        $this->withHeaders($bearer)->putJson('/api/v1/console/update', ['email' => 'attacker@example.test'])
            ->assertForbidden();
        $this->assertNotSame('attacker@example.test', $admin->fresh()->email);
    }
}
