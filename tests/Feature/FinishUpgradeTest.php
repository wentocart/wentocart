<?php

namespace Tests\Feature;

use App\Domain\Platform\Upgrade\PlatformMeta;
use App\Models\Admin;
use App\Domain\Auth\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class FinishUpgradeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Cache::flush();
    }

    private function superAdmin(): Admin
    {
        $admin = Admin::query()->whereHas('roles', fn ($q) => $q->where('slug', 'super_admin'))->firstOrFail();
        $admin->forceFill(['password' => 'Upgrade-Pass-123', 'is_enabled' => true])->save();

        return $admin;
    }

    public function test_admin_pages_wait_for_finish_upgrade_and_one_click_applies_it(): void
    {
        $admin = $this->superAdmin();
        PlatformMeta::stamp('1.0.0');
        $this->assertTrue(PlatformMeta::upgradePending());

        $this->get('/admin/customers')->assertRedirect('/admin/finish-upgrade');
        $this->get('/admin/login')->assertRedirect('/admin/finish-upgrade');
        $this->getJson('/admin/customers')->assertStatus(503);
        $this->get('/')->assertStatus(503);

        $this->get('/admin/finish-upgrade')->assertOk()
            ->assertSee('Finish upgrading WentoCart')
            ->assertSee('1.0.0 → '.PlatformMeta::codeVersion());

        $this->post('/admin/finish-upgrade', ['email' => $admin->email, 'password' => 'wrong-password', 'skip_backup' => 1])
            ->assertStatus(422)->assertSee('do not match an active super admin');
        $this->assertTrue(PlatformMeta::upgradePending());

        $this->post('/admin/finish-upgrade', ['email' => strtoupper($admin->email), 'password' => 'Upgrade-Pass-123', 'skip_backup' => 1])
            ->assertRedirect('/admin/login');

        $this->assertSame(PlatformMeta::codeVersion(), PlatformMeta::installedVersion());
        $this->assertFalse(PlatformMeta::upgradePending());
        $this->get('/admin/finish-upgrade')->assertRedirect('/admin');
        $this->get('/admin/login')->assertOk();
    }

    public function test_only_an_enabled_super_admin_can_run_it(): void
    {
        $super = $this->superAdmin();
        $staff = Admin::query()->create([
            'name' => 'Staff', 'email' => 'staff.upgrade@example.com', 'password' => 'Upgrade-Pass-123', 'is_enabled' => true,
        ]);
        $role = Role::query()->where('slug', '!=', 'super_admin')->first();
        if ($role) {
            $staff->roles()->attach($role->id);
        }
        PlatformMeta::stamp('1.0.0');

        $this->post('/admin/finish-upgrade', ['email' => $staff->email, 'password' => 'Upgrade-Pass-123', 'skip_backup' => 1])->assertStatus(422);

        $super->forceFill(['is_enabled' => false])->save();
        $this->post('/admin/finish-upgrade', ['email' => $super->email, 'password' => 'Upgrade-Pass-123', 'skip_backup' => 1])->assertStatus(422);

        $this->assertTrue(PlatformMeta::upgradePending());
    }

    public function test_page_is_not_reachable_when_nothing_is_pending(): void
    {
        $this->get('/admin/finish-upgrade')->assertRedirect('/admin');
        $this->post('/admin/finish-upgrade', ['email' => 'x@example.com', 'password' => 'x'])->assertRedirect('/admin');
    }
}
