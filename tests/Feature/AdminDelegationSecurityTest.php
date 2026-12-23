<?php

namespace Tests\Feature;

use App\Domain\Ai\AiProviderFactory;
use App\Domain\Ai\AiSettings;
use App\Domain\Ai\AssistantSettings;
use App\Domain\Ai\Contracts\AiProvider;
use App\Domain\Ai\Models\AiAssistantChat;
use App\Domain\Auth\Models\Permission;
use App\Domain\Auth\Models\Role;
use App\Domain\Auth\PageCatalog;
use App\Domain\Ops\AutomationEngine;
use App\Domain\Ops\Models\Automation;
use App\Domain\Ops\Models\CommerceEvent;
use App\Domain\Ops\Operator;
use App\Domain\Settings\ShopSetting;
use App\Models\Admin;
use App\Domain\Customer\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Security: delegated staff permissions must not be widened through automations, the
 * AI assistant, the SEO page or permission aliases (audit findings M7-M10).
 */
class AdminDelegationSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        AiProviderFactory::fake(null);
        parent::tearDown();
    }

    /**
     * @param  list<string>  $slugs
     */
    private function staff(array $slugs, string $key = 'staff'): Admin
    {
        $admin = Admin::query()->forceCreate([
            'name' => 'Staff '.$key,
            'email' => $key.'@example.test',
            'password' => Hash::make('StaffPass1!'),
            'is_enabled' => true,
        ]);
        $role = Role::query()->forceCreate(['slug' => 'role-'.$key, 'name' => 'Role '.$key]);
        $ids = collect($slugs)->map(fn (string $slug) => Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'test'],
        )->id)->all();
        $role->permissions()->sync($ids);
        $admin->roles()->sync([$role->id]);

        return $admin->fresh();
    }

    private function superAdmin(): Admin
    {
        $admin = Admin::query()->firstOrFail();
        $this->assertTrue($admin->isSuperAdmin());

        return $admin;
    }

    private function fireEvent(string $name): void
    {
        $event = new CommerceEvent;
        $event->forceFill(['name' => $name, 'payload' => [], 'operation_id' => null]);
        app(AutomationEngine::class)->handle($event);
    }

    // ---- M7: automations -------------------------------------------------------

    public function test_automation_save_requires_the_abilitys_permission(): void
    {
        $this->seed();
        ShopSetting::put('privacy.customer_mfa', true);
        $staff = $this->staff(['ops.automations']);
        $this->actingAs($staff, 'admin');

        $this->post('/admin/automations', [
            'name' => 'Turn off customer MFA',
            'event' => 'product.updated',
            'ability' => 'settings.put',
            'action_input' => json_encode(['key' => 'privacy.customer_mfa', 'value' => false]),
        ])->assertSessionHasErrors('ability');

        $this->post('/admin/automations', [
            'name' => 'Change emails',
            'event' => 'product.updated',
            'ability' => 'customers.customer.update',
            'action_input' => json_encode(['id' => 1, 'fields' => ['email' => 'attacker@example.test']]),
        ])->assertSessionHasErrors('ability');

        $this->assertSame(0, Automation::query()->count());
    }

    public function test_settings_staff_cannot_automate_or_operate_security_settings(): void
    {
        $this->seed();
        ShopSetting::put('privacy.customer_mfa', true);
        $staff = $this->staff(['ops.automations', 'settings.store']);
        $this->actingAs($staff, 'admin');

        $this->post('/admin/automations', [
            'name' => 'Turn off customer MFA',
            'event' => 'product.updated',
            'ability' => 'settings.put',
            'action_input' => json_encode(['key' => 'privacy.customer_mfa', 'value' => false]),
        ])->assertSessionHasErrors('ability');
        $this->post('/admin/automations', [
            'name' => 'Turn off customer MFA (bulk)',
            'event' => 'product.updated',
            'ability' => 'settings.bulk',
            'action_input' => json_encode(['values' => ['shop.name' => 'x', 'privacy.customer_mfa' => false]]),
        ])->assertSessionHasErrors('ability');
        $this->assertSame(0, Automation::query()->count());

        // A non-security setting still works and records the author.
        $this->post('/admin/automations', [
            'name' => 'Harmless',
            'event' => 'product.updated',
            'ability' => 'settings.put',
            'action_input' => json_encode(['key' => 'seo.merchant_feed', 'value' => true]),
        ])->assertSessionHasNoErrors();
        $this->assertSame($staff->id, (int) Automation::query()->firstOrFail()->author_admin_id);

        // The Operator applies the same rule to interactive runs.
        try {
            app(Operator::class)->execute('settings.put', ['key' => 'privacy.customer_mfa', 'value' => false], ['source' => 'admin']);
            $this->fail('settings.store staff must not change customer MFA through the Operator.');
        } catch (InvalidArgumentException) {
        }
        $this->assertTrue(ShopSetting::bool('privacy.customer_mfa', false));
    }

    public function test_automation_runs_only_with_its_authors_current_rights(): void
    {
        $this->seed();
        ShopSetting::put('privacy.customer_mfa', true);
        $super = $this->superAdmin();
        $weak = $this->staff(['ops.automations']);

        // Legacy row (no author) and a row authored by staff without the permission.
        Automation::query()->create([
            'name' => 'Legacy', 'event' => 'test.fire', 'ability' => 'settings.put',
            'action_input' => ['key' => 'privacy.customer_mfa', 'value' => false],
        ]);
        Automation::query()->create([
            'name' => 'Weak author', 'event' => 'test.fire', 'ability' => 'settings.put',
            'action_input' => ['key' => 'privacy.customer_mfa', 'value' => false], 'author_admin_id' => $weak->id,
        ]);
        $this->fireEvent('test.fire');
        $this->assertTrue(ShopSetting::bool('privacy.customer_mfa', false));

        // A super admin's automation runs...
        Automation::query()->delete();
        $rule = Automation::query()->create([
            'name' => 'By super', 'event' => 'test.fire', 'ability' => 'settings.put',
            'action_input' => ['key' => 'privacy.customer_mfa', 'value' => false], 'author_admin_id' => $super->id,
        ]);
        $this->fireEvent('test.fire');
        $this->assertFalse(ShopSetting::bool('privacy.customer_mfa', true));

        // ...but stops once the author is disabled.
        ShopSetting::put('privacy.customer_mfa', true);
        $super->forceFill(['is_enabled' => false])->save();
        $this->fireEvent('test.fire');
        $this->assertTrue(ShopSetting::bool('privacy.customer_mfa', false));
        $this->assertSame('failed', $rule->runs()->latest('id')->value('status'));
    }

    // ---- M8: admin AI assistant ---------------------------------------------------

    /**
     * @return object{prompts: list<string>}
     */
    private function fakeAssistantReturning(string $sql): object
    {
        AiSettings::saveFlags(['enabled' => true, 'content_enabled' => true]);
        AssistantSettings::save(['assistant_enabled' => true]);
        AiSettings::upsertConnection(null, [
            'driver' => 'openai', 'label' => 'Test', 'api_key' => 'sk-test', 'model' => 'gpt-4o-mini',
        ]);
        $box = (object) ['prompts' => [], 'sql' => $sql];
        AiProviderFactory::fake(new class($box) implements AiProvider
        {
            public function __construct(private object $box) {}

            public function name(): string
            {
                return 'openai';
            }

            public function complete(string $prompt, array $options = []): string
            {
                $this->box->prompts[] = $prompt;

                return match (true) {
                    str_contains($prompt, 'SELECT compiler') => $this->box->sql,
                    str_contains($prompt, 'db, admin, or general') => 'db',
                    str_contains($prompt, 'select, insert, update, delete') => 'select',
                    str_contains($prompt, 'product, order, customer') => 'customer',
                    default => 'Here you go.',
                };
            }
        });

        return $box;
    }

    private function askAs(Admin $admin, string $question): \Illuminate\Testing\TestResponse
    {
        $this->actingAs($admin, 'admin');
        $chat = AiAssistantChat::query()->create([
            'admin_id' => $admin->id, 'title' => 'Chat', 'context_json' => [], 'messages_json' => [],
        ]);

        return $this->postJson('/admin/ai/assistant/ask', ['question' => $question, 'chat_id' => $chat->id]);
    }

    public function test_assistant_does_not_read_customer_or_order_pii_without_permission(): void
    {
        $this->seed();
        Customer::query()->forceCreate([
            'name' => 'Pii Person', 'email' => 'pii-person@example.test', 'password' => Hash::make('x'), 'is_enabled' => true,
        ]);
        $box = $this->fakeAssistantReturning('SELECT id, name, email FROM customers');
        $staff = $this->staff(['catalog.products']);

        $response = $this->askAs($staff, 'List customer emails');
        $response->assertOk();
        $this->assertStringNotContainsString('pii-person@example.test', $response->getContent());
        $compiler = collect($box->prompts)->first(fn (string $p) => str_contains($p, 'SELECT compiler'));
        $this->assertNotNull($compiler);
        $this->assertDoesNotMatchRegularExpression('/^customers$/m', $compiler);
        $this->assertDoesNotMatchRegularExpression('/^orders$/m', $compiler);
        $this->assertMatchesRegularExpression('/^products$/m', $compiler);
    }

    public function test_assistant_still_reads_customers_for_customer_staff(): void
    {
        $this->seed();
        Customer::query()->forceCreate([
            'name' => 'Pii Person', 'email' => 'pii-person@example.test', 'password' => Hash::make('x'), 'is_enabled' => true,
        ]);
        $this->fakeAssistantReturning("SELECT id, name, email FROM customers WHERE email = 'pii-person@example.test'");
        $staff = $this->staff(['customers.manage'], 'care');

        $this->askAs($staff, 'List customer emails')
            ->assertOk()
            ->assertSee('pii-person@example.test', false);
    }

    // ---- M9: MFA switches on the SEO page ----------------------------------------

    public function test_seo_staff_cannot_change_mfa_switches(): void
    {
        $this->seed();
        // admin_mfa stays off here: turning it on would send the staff user to enrollment.
        ShopSetting::put('privacy.admin_mfa', false);
        ShopSetting::put('privacy.customer_mfa', true);
        $staff = $this->staff(['settings.seo']);
        $this->actingAs($staff, 'admin');
        $this->get('/admin/seo')->assertOk()->assertInertia(fn ($page) => $page->where('seo.can_manage_mfa', false));

        $this->put('/admin/seo', [
            'title_pattern' => '{title} | {shop}',
            'default_robots' => 'index,follow',
            'locale_url_mode' => 'cookie',
            'sitemap_enabled' => true,
            'meta_pixel_id' => '12345',
            'admin_mfa' => true,
            'customer_mfa' => false,
        ])->assertSessionHasNoErrors();

        $this->assertFalse(ShopSetting::bool('privacy.admin_mfa', true));
        $this->assertTrue(ShopSetting::bool('privacy.customer_mfa', false));
        // The rest of the SEO form still saves.
        $this->assertSame('12345', (string) ShopSetting::get('privacy.meta_pixel_id', ''));
    }

    public function test_super_admin_can_change_mfa_switches_on_seo_page(): void
    {
        $this->seed();
        ShopSetting::put('privacy.customer_mfa', false);
        $this->actingAs($this->superAdmin(), 'admin');
        $this->get('/admin/seo')->assertOk()->assertInertia(fn ($page) => $page->where('seo.can_manage_mfa', true));

        $this->put('/admin/seo', [
            'title_pattern' => '{title} | {shop}',
            'default_robots' => 'index,follow',
            'locale_url_mode' => 'cookie',
            'sitemap_enabled' => true,
            'customer_mfa' => true,
        ])->assertSessionHasNoErrors();

        $this->assertTrue(ShopSetting::bool('privacy.customer_mfa', false));
    }

    // ---- M10: permission aliases --------------------------------------------------

    public function test_cms_manage_does_not_grant_extension_install(): void
    {
        $this->assertTrue(PageCatalog::grants(['cms.manage'], 'cms.pages'));
        $this->assertTrue(PageCatalog::grants(['cms.manage'], 'cms.blocks'));
        $this->assertFalse(PageCatalog::grants(['cms.manage'], 'apps.manage'));
        $this->assertTrue(PageCatalog::grants(['apps.manage'], 'apps.manage'));

        $this->seed();
        $editor = $this->staff(['cms.manage'], 'editor');
        $this->actingAs($editor, 'admin');
        $this->get('/admin/cms')->assertOk();
        $this->get('/admin/apps')->assertForbidden();
        $this->post('/admin/extensions', [])->assertForbidden();
    }

    public function test_ai_chat_reviewers_do_not_get_provider_keys_or_operator(): void
    {
        $this->assertFalse(PageCatalog::grants(['settings.ai.admin'], 'settings.ai'));
        $this->assertFalse(PageCatalog::grants(['settings.ai.admin'], 'ops.operator'));
        $this->assertFalse(PageCatalog::grants(['settings.ai.customer'], 'settings.ai'));
        $this->assertFalse(PageCatalog::grants(['ops.operator'], 'settings.ai'));
        // The broader permissions still include the narrower pages.
        $this->assertTrue(PageCatalog::grants(['settings.ai'], 'settings.ai.admin'));
        $this->assertTrue(PageCatalog::grants(['settings.ai'], 'settings.ai.customer'));
        $this->assertTrue(PageCatalog::grants(['settings.manage'], 'ops.operator'));

        $this->seed();
        $reviewer = $this->staff(['settings.ai.admin'], 'reviewer');
        $this->actingAs($reviewer, 'admin');
        $this->get('/admin/ai/logs')->assertOk();
        $this->get('/admin/ai')->assertForbidden();
        $this->post('/admin/ai/connections', [])->assertForbidden();
        $this->get('/admin/operator')->assertForbidden();
    }
}
