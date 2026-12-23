<?php

namespace Tests\Feature;

use App\Domain\Auth\Models\CustomerSocialIdentity;
use App\Domain\Customer\Models\Customer;
use App\Domain\Plugin\PluginInstaller;
use App\Domain\Plugin\PluginKernel;
use App\Domain\Plugin\PluginRegistry;
use App\Domain\Settings\ShopSetting;
use App\Domain\Store\StoreContext;
use App\Models\Admin;
use App\Support\Hooks\HookManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Tests\TestCase;
use ZipArchive;

class SocialAuthExtensionApiTest extends TestCase
{
    use RefreshDatabase;

    /** The fixture app this test installs; it must not exist before the test runs. */
    private const FIXTURE_DIR = 'extensions/weblytic/wtcsocialsignin';

    protected function setUp(): void
    {
        parent::setUp();
        PluginKernel::reset();
        // extensions/weblytic holds the real bundled apps: never touch anything but the fixture folder.
        $this->assertDirectoryDoesNotExist(
            base_path(self::FIXTURE_DIR),
            self::FIXTURE_DIR.' already exists; refusing to overwrite or delete it.'
        );
    }

    protected function tearDown(): void
    {
        PluginKernel::reset();
        // Remove only what this test created.
        File::deleteDirectory(base_path(self::FIXTURE_DIR));
        File::deleteDirectory(storage_path('app/plugin-backups/weblytic/wtcsocialsignin'));
        parent::tearDown();
    }

    public function test_zipped_social_extension_installs_renders_login_slot_and_completes_oauth_flows(): void
    {
        $this->seed();
        $this->actingAs(Admin::query()->first(), 'admin');

        $zipPath = $this->createSocialPluginZip(withCapability: true);
        try {
            $upload = new UploadedFile($zipPath, 'wtcsocialsignin.zip', 'application/zip', null, true);
            $manifest = app(PluginInstaller::class)->install($upload);
        } finally {
            @unlink($zipPath);
        }

        $this->assertSame('weblytic/wtcsocialsignin', $manifest->id());

        $this->post('/admin/apps/weblytic/wtcsocialsignin/enable', ['enabled' => true])->assertRedirect();
        PluginKernel::reset();
        app(PluginKernel::class)->boot();

        // 1. Storefront login slot exposes provider buttons without touching theme/core files.
        $shopRes = $this->getJson('/api/v1/shop')->assertOk();
        $loginSlots = $shopRes->json('modules.login_form');
        $this->assertIsArray($loginSlots);
        $this->assertCount(2, $loginSlots);
        $this->assertSame('PayPal', $loginSlots[0]['label']);
        $this->assertSame('/m/weblytic/wtcsocialsignin/redirect?provider=paypal', $loginSlots[0]['href']);

        // 2. New customer via OAuth callback (PayPal): creates customer, links provider ID, fires customer.login, redirects /account.
        $beforeSession = $this->app['session']->getId();
        $this->get('/m/weblytic/wtcsocialsignin/callback?provider=paypal&sub=pp-100&email=jane@example.com&first=Jane&last=Doe')
            ->assertRedirect('/account');

        $this->assertTrue(Auth::guard('customer')->check());
        $customer = Auth::guard('customer')->user();
        $this->assertSame('jane@example.com', $customer->email);
        $this->assertNotSame($beforeSession, $this->app['session']->getId());
        $this->assertSame(1, CustomerSocialIdentity::query()
            ->where('customer_id', $customer->id)
            ->where('provider', 'paypal')
            ->where('provider_id', 'pp-100')
            ->count());
        $plugin = app(PluginKernel::class)->instance('weblytic', 'wtcsocialsignin');
        $this->assertNotNull($plugin);
        $this->assertSame($customer->id, (int) $plugin->context()->settings()->get('login_fired_id', 0));

        Auth::guard('customer')->logout();
        $this->app['session']->invalidate();

        // 3. Subsequent login with another provider (X) + same verified email matches & links without duplicating customer.
        $this->get('/m/weblytic/wtcsocialsignin/callback?provider=x&sub=x-999&email=jane@example.com&verified=1&first=Jane&last=Doe')
            ->assertRedirect('/account');

        $this->assertSame(1, Customer::query()->where('email', 'jane@example.com')->count());
        $this->assertSame(1, CustomerSocialIdentity::query()
            ->where('customer_id', $customer->id)
            ->where('provider', 'x')
            ->where('provider_id', 'x-999')
            ->count());

        Auth::guard('customer')->logout();
        $this->app['session']->invalidate();

        // 4. Subsequent login with saved provider_id (even if provider email is different) finds the linked customer.
        $this->get('/m/weblytic/wtcsocialsignin/callback?provider=x&sub=x-999&email=jane@example.com')
            ->assertRedirect('/account');
        $this->assertSame($customer->id, Auth::guard('customer')->id());

        Auth::guard('customer')->logout();
        $this->app['session']->invalidate();

        // 5. MFA-enabled customer is redirected to MFA challenge without logging in.
        $customer->forceFill([
            'totp_secret' => 'JBSWY3DPEHPK3PXP',
            'totp_confirmed_at' => now(),
        ])->save();

        $this->get('/m/weblytic/wtcsocialsignin/callback?provider=paypal&sub=pp-100&email=jane@example.com')
            ->assertRedirect('/login?social=mfa');
        $this->assertFalse(Auth::guard('customer')->check());
        $this->assertSame($customer->id, (int) $this->app['session']->get('customer.mfa_pending_id'));

        $this->app['session']->invalidate();

        // 6. Disabled customer is blocked cleanly.
        $customer->forceFill([
            'totp_secret' => null,
            'totp_confirmed_at' => null,
            'is_enabled' => false,
        ])->save();

        $this->get('/m/weblytic/wtcsocialsignin/callback?provider=paypal&sub=pp-100&email=jane@example.com')
            ->assertRedirect('/login?social=disabled');
        $this->assertFalse(Auth::guard('customer')->check());

        // 7. Pending approval activation rule puts newly created customer into pending state.
        ShopSetting::put('customers.account_activation', 'admin_approval');
        $this->get('/m/weblytic/wtcsocialsignin/callback?provider=linkedin&sub=li-777&email=pending@example.com&first=Pat&last=Pending')
            ->assertRedirect('/register/pending');
        $this->assertFalse(Auth::guard('customer')->check());
        $pendingCustomer = Customer::query()->where('email', 'pending@example.com')->first();
        $this->assertNotNull($pendingCustomer);
        $this->assertFalse((bool) $pendingCustomer->is_enabled);
    }

    public function test_social_login_api_rejects_extension_without_capability(): void
    {
        $this->seed();
        $this->actingAs(Admin::query()->first(), 'admin');

        $zipPath = $this->createSocialPluginZip(withCapability: false);
        try {
            $upload = new UploadedFile($zipPath, 'wtcsocialsignin.zip', 'application/zip', null, true);
            app(PluginInstaller::class)->install($upload);
        } finally {
            @unlink($zipPath);
        }

        $this->post('/admin/apps/weblytic/wtcsocialsignin/enable', ['enabled' => true])->assertRedirect();
        PluginKernel::reset();
        app(PluginKernel::class)->boot();

        $this->withoutExceptionHandling();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('auth.social.login');

        $this->get('/m/weblytic/wtcsocialsignin/callback?provider=google&sub=g-1&email=no-cap@example.com');
    }

    protected function createSocialPluginZip(bool $withCapability): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'wtcsocial_').'.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE));

        $caps = ['storefront.slot', 'storefront.pages', 'hook.listen', 'settings'];
        if ($withCapability) {
            $caps[] = 'auth.social.login';
        }

        $manifest = [
            'schema' => 1,
            'vendor' => 'weblytic',
            'name' => 'wtcsocialsignin',
            'version' => '1.0.0',
            'type' => 'safe',
            'title' => 'WTC Social Sign-In',
            'description' => 'OAuth social sign-in extension test fixture.',
            'entry' => 'src/Plugin.php',
            'capabilities' => $caps,
            'hooks' => ['action.customer.login.after'],
        ];

        $pluginPhp = <<<'PHP'
<?php

namespace Modules\Weblytic\Wtcsocialsignin;

use App\Domain\Plugin\Support\BasePlugin;
use Modules\Weblytic\Wtcsocialsignin\Http\CallbackController;

class Plugin extends BasePlugin
{
    public function boot(): void
    {
        $this->slots()->on('storefront.login.form', function (): array {
            return [
                [
                    'type' => 'button',
                    'label' => 'PayPal',
                    'href' => '/m/weblytic/wtcsocialsignin/redirect?provider=paypal',
                ],
                [
                    'type' => 'button',
                    'label' => 'X',
                    'href' => '/m/weblytic/wtcsocialsignin/redirect?provider=x',
                ],
            ];
        });

        $this->actions()->after('customer.login', function (array $payload): array {
            $this->settings()->set('login_fired_id', (int) ($payload['id'] ?? 0));

            return $payload;
        });

        $this->pages()->front('callback', CallbackController::class, false);
    }
}
PHP;

        $controllerPhp = <<<'PHP'
<?php

namespace Modules\Weblytic\Wtcsocialsignin\Http;

use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use App\Domain\Plugin\Support\PluginResponse;

class CallbackController extends ModuleController
{
    public function indexResponse(ModuleRequest $request): object
    {
        $profile = [
            'provider' => $request->string('provider', 'google'),
            'provider_id' => $request->string('sub', ''),
            'email' => $request->string('email', ''),
            'first_name' => $request->string('first', 'Jane'),
            'last_name' => $request->string('last', 'Doe'),
            'remember' => true,
        ];
        // Only a provider that vouches for the address may link it to an existing account.
        if ($request->string('verified', '') === '1') {
            $profile['email_verified'] = true;
        }
        $result = $this->auth()->socialLogin($profile);

        return PluginResponse::redirect($result['redirect']);
    }
}
PHP;

        $zip->addFromString('wtcsocialsignin/app.json', json_encode($manifest, JSON_PRETTY_PRINT));
        $zip->addFromString('wtcsocialsignin/README.md', "# WTC Social Sign-In\n");
        $zip->addFromString('wtcsocialsignin/src/Plugin.php', $pluginPhp);
        $zip->addFromString('wtcsocialsignin/src/Http/CallbackController.php', $controllerPhp);
        $zip->close();

        return $tmp;
    }
}
