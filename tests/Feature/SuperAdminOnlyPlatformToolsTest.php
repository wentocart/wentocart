<?php

namespace Tests\Feature;

use App\Domain\Auth\Models\Permission;
use App\Domain\Auth\Models\Role;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Security: the SQL console and platform upgrade / restore / backup download run code or
 * expose credentials, so a delegated "Advanced settings" staff role must not reach them.
 */
class SuperAdminOnlyPlatformToolsTest extends TestCase
{
    use RefreshDatabase;

    private function advancedStaff(): Admin
    {
        $admin = Admin::query()->forceCreate([
            'name' => 'Advanced Staff',
            'email' => 'advanced-staff@example.test',
            'password' => Hash::make('StaffPass1!'),
            'is_enabled' => true,
        ]);
        $role = Role::query()->forceCreate(['slug' => 'advanced-staff', 'name' => 'Advanced staff']);
        $ids = collect(['settings.advanced', 'settings.manage'])->map(fn (string $slug) => Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'test'],
        )->id)->all();
        $role->permissions()->sync($ids);
        $admin->roles()->sync([$role->id]);

        return $admin->fresh();
    }

    public function test_advanced_staff_cannot_use_sql_console_or_platform_upgrade(): void
    {
        $this->seed();
        $staff = $this->advancedStaff();
        $this->assertTrue($staff->hasPermission('settings.advanced'));
        $this->assertFalse($staff->isSuperAdmin());
        $this->actingAs($staff, 'admin');

        $this->post('/admin/advanced/queries/run', ['sql' => 'SELECT * FROM admins'])->assertForbidden();
        $this->post('/admin/platform-upgrade/upload', [
            'package' => UploadedFile::fake()->create('upgrade.zip', 10, 'application/zip'),
        ])->assertForbidden();
        $this->post('/admin/platform-upgrade/restore', ['backup' => 'x'])->assertForbidden();
        $this->post('/admin/platform-upgrade/backup')->assertForbidden();
        $this->get('/admin/platform-upgrade/backups/any/download/database.sql')->assertForbidden();

        // The rest of the Advanced page stays available to the role.
        $this->get('/admin/advanced')->assertOk();
    }

    public function test_super_admin_still_reaches_platform_tools(): void
    {
        $this->seed();
        $admin = Admin::query()->firstOrFail();
        $this->assertTrue($admin->isSuperAdmin());
        $this->actingAs($admin, 'admin');

        $this->get('/admin/platform-upgrade/status')->assertOk();
    }
}
