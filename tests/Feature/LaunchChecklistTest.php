<?php

namespace Tests\Feature;

use App\Domain\Dashboard\LaunchChecklist;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class LaunchChecklistTest extends TestCase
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
        return Admin::query()->whereHas('roles', fn ($q) => $q->where('slug', 'super_admin'))->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function launch(Admin $admin): array
    {
        $page = $this->actingAs($admin, 'admin')->get('/admin/dashboards')->assertOk()->viewData('page');

        return (array) ($page['props']['launch'] ?? []);
    }

    /** @param  array<string, mixed>  $launch */
    private function step(array $launch, string $key): array
    {
        foreach ($launch['steps'] ?? [] as $step) {
            if ($step['key'] === $key) {
                return $step;
            }
        }
        $this->fail('Step '.$key.' missing.');
    }

    public function test_a_step_can_be_marked_done_by_hand_and_undone(): void
    {
        $admin = $this->superAdmin();
        $before = $this->launch($admin);
        // The test shop runs on http://localhost, so the domain check cannot pass on its own.
        $this->assertFalse($this->step($before, 'domain')['done']);

        $this->actingAs($admin, 'admin')->post('/admin/dashboards/launch-checklist/steps', ['step' => 'domain', 'done' => true])->assertRedirect();
        $marked = $this->launch($admin);
        $this->assertTrue($this->step($marked, 'domain')['done']);
        $this->assertTrue($this->step($marked, 'domain')['marked']);
        $this->assertSame($before['done'] + 1, $marked['done']);
        $this->assertSame(['domain'], LaunchChecklist::marked());

        $this->actingAs($admin, 'admin')->post('/admin/dashboards/launch-checklist/steps', ['step' => 'domain', 'done' => false])->assertRedirect();
        $undone = $this->launch($admin);
        $this->assertFalse($this->step($undone, 'domain')['done']);
        $this->assertFalse($this->step($undone, 'domain')['marked']);
        $this->assertSame($before['done'], $undone['done']);
    }

    public function test_a_step_that_passes_its_check_is_a_normal_tick_even_if_marked(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin, 'admin')->post('/admin/dashboards/launch-checklist/steps', ['step' => 'live', 'done' => true]);

        $live = $this->step($this->launch($admin), 'live');
        $this->assertTrue($live['done']);
        $this->assertFalse($live['marked'], 'Maintenance is off, so the real check passes.');
    }

    public function test_only_known_steps_the_admin_can_see(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin, 'admin')->post('/admin/dashboards/launch-checklist/steps', ['step' => 'nonsense', 'done' => true])
            ->assertSessionHasErrors('step');

        $staff = Admin::query()->create([
            'name' => 'No Roles', 'email' => 'no.roles@example.com', 'password' => 'Launch-Pass-123', 'is_enabled' => true,
        ]);
        $this->actingAs($staff, 'admin')->post('/admin/dashboards/launch-checklist/steps', ['step' => 'domain', 'done' => true])
            ->assertForbidden();
        $this->assertSame([], LaunchChecklist::marked());
    }
}
