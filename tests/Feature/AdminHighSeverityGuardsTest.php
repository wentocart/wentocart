<?php

namespace Tests\Feature;

use App\Domain\Api\Graphql\AdminGraphqlFieldPermissions;
use App\Domain\Auth\Models\Permission;
use App\Domain\Auth\Models\Role;
use App\Domain\Catalog\Models\Product;
use App\Domain\Settings\AdminSelectQuery;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Security regressions for audit findings H7 (product video upload), H8 (SQL console
 * credentials / TOTP at rest) and H9 (admin GraphQL root fields without permission checks).
 */
class AdminHighSeverityGuardsTest extends TestCase
{
    use RefreshDatabase;

    private function staff(array $permissionSlugs): Admin
    {
        $suffix = strtolower(substr(uniqid(), -6));
        $admin = Admin::query()->forceCreate([
            'name' => 'Staff '.$suffix,
            'email' => 'staff-'.$suffix.'@example.test',
            'password' => Hash::make('StaffPass1!'),
            'is_enabled' => true,
        ]);
        $role = Role::query()->forceCreate(['slug' => 'role-'.$suffix, 'name' => 'Role '.$suffix]);
        $role->permissions()->sync(collect($permissionSlugs)->map(fn (string $slug) => Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'test'],
        )->id)->all());
        $admin->roles()->sync([$role->id]);

        return $admin->fresh();
    }

    private function gql(string $query): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/console/graphql', ['query' => $query]);
    }

    public function test_catalog_staff_cannot_read_orders_or_manage_staff_over_graphql(): void
    {
        $this->seed();
        $this->actingAs($this->staff(['catalog.products']), 'admin');

        $this->gql('{ orders { number } }')->assertForbidden();
        $this->gql('{ order(number: "1") { number } }')->assertForbidden();
        $this->gql('{ adminCustomers { id } }')->assertForbidden();
        $this->gql('query Q { ...F } fragment F on Query { orders { number } }')->assertForbidden();
        $this->gql('{ products { id } x: orders { number } }')->assertForbidden();
        $this->gql('mutation { createIntegrationToken(name: "x") { id } }')->assertForbidden();
        $this->gql('mutation { impersonateCustomer(customerId: 1) { __typename } }')->assertForbidden();

        $this->gql('{ products { id } }')->assertOk()->assertJsonMissingPath('errors');
        $this->gql('{ __typename }')->assertOk();
    }

    public function test_super_admin_and_order_staff_still_read_orders(): void
    {
        $this->seed();
        $this->actingAs(Admin::query()->firstOrFail(), 'admin');
        $this->gql('{ orders { number } }')->assertOk()->assertJsonMissingPath('errors');

        $this->actingAs($this->staff(['orders.manage']), 'admin');
        $this->gql('{ orders { number } }')->assertOk()->assertJsonMissingPath('errors');
    }

    public function test_field_permission_mapping(): void
    {
        $this->assertSame(['orders.manage'], AdminGraphqlFieldPermissions::requiredFor('applyCouponAdminCart'));
        $this->assertSame(['marketing.discounts'], AdminGraphqlFieldPermissions::requiredFor('createAdminMarketingCartDiscountRule'));
        $this->assertSame(['taxes.manage'], AdminGraphqlFieldPermissions::requiredFor('adminSettingsTaxRates'));
        $this->assertSame('super', AdminGraphqlFieldPermissions::requiredFor('createAdminUser'));
        $this->assertSame('super', AdminGraphqlFieldPermissions::requiredFor('someFutureResolver'));
        $this->assertNull(AdminGraphqlFieldPermissions::requiredFor('adminProfile'));
    }

    public function test_product_video_upload_accepts_only_mp4_or_webm(): void
    {
        $this->seed();
        $this->actingAs($this->staff(['catalog.products']), 'admin');
        $product = Product::query()->firstOrFail();
        $url = '/api/v1/console/products/'.$product->id.'/videos';

        $html = UploadedFile::fake()->createWithContent('x.html', '<script>alert(1)</script>');
        $this->post($url, ['video' => $html], ['Accept' => 'application/json'])->assertStatus(422);
        // Real file so the MIME type is sniffed from content, as in production.
        $tmp = tempnam(sys_get_temp_dir(), 'vid');
        file_put_contents($tmp, '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>');
        $svg = new UploadedFile($tmp, 'x.mp4', null, null, true);
        $this->post($url, ['video' => $svg], ['Accept' => 'application/json'])->assertStatus(422);
        $this->postJson($url, ['video_url' => 'javascript:alert(1)'])->assertStatus(422);

        $this->postJson($url, ['video_url' => 'https://cdn.example.test/v.mp4'])->assertCreated();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function credentialQueries(): array
    {
        return [
            'star from admins' => ['SELECT * FROM admins'],
            'qualified star' => ['SELECT a.* FROM admins a'],
            'tokens table' => ['SELECT id FROM personal_access_tokens'],
            'payment config' => ['SELECT id, code FROM payment_methods'],
            'totp column' => ['SELECT id, totp_secret FROM customers'],
            'quoted totp column' => ['SELECT id, `totp_secret` FROM customers'],
        ];
    }

    #[DataProvider('credentialQueries')]
    public function test_sql_console_refuses_credentials(string $sql): void
    {
        $this->expectException(InvalidArgumentException::class);
        AdminSelectQuery::prepare($sql);
    }

    public function test_sql_console_still_allows_business_queries(): void
    {
        $this->assertStringContainsString('orders', AdminSelectQuery::prepare('SELECT id, number, grand_total FROM orders'));
        $this->assertStringContainsString('admins', AdminSelectQuery::prepare('SELECT id, name, email FROM admins'));
    }

    public function test_totp_secret_is_encrypted_at_rest(): void
    {
        $this->seed();
        $admin = Admin::query()->firstOrFail();
        $admin->forceFill(['totp_secret' => 'JBSWY3DPEHPK3PXP'])->save();

        $raw = (string) DB::table('admins')->where('id', $admin->id)->value('totp_secret');
        $this->assertNotSame('JBSWY3DPEHPK3PXP', $raw);
        $this->assertSame('JBSWY3DPEHPK3PXP', $admin->fresh()->totp_secret);

        // A legacy plaintext seed still reads until the migration encrypts it.
        DB::table('admins')->where('id', $admin->id)->update(['totp_secret' => 'LEGACYPLAINSEED2']);
        $this->assertSame('LEGACYPLAINSEED2', $admin->fresh()->totp_secret);
    }
}
