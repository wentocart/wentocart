<?php

namespace Tests\Feature\R11;

use App\Domain\Installer\ApacheHtaccess;
use App\Domain\Plugin\BundledPaymentExtensions;
use App\Domain\Plugin\Models\InstalledPlugin;
use App\Domain\Plugin\PluginInstaller;
use App\Domain\Plugin\PluginKernel;
use App\Domain\Plugin\PluginRegistry;
use App\Domain\Plugin\Support\PluginSettings;
use App\Domain\Settings\ShopSetting;
use App\Http\Controllers\Storefront\ApplePayDomainController;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BundledPaymentsPlatformTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        PluginKernel::reset();
    }

    private function bundled(): BundledPaymentExtensions
    {
        return app(BundledPaymentExtensions::class);
    }

    private function row(string $name): ?InstalledPlugin
    {
        return InstalledPlugin::query()->where('vendor', 'weblytic')->where('name', $name)->first();
    }

    private function setting(string $name, string $key): mixed
    {
        $manifest = app(PluginRegistry::class)->find('weblytic', $name);
        $this->assertNotNull($manifest);

        return (new PluginSettings($manifest))->get($key);
    }

    public function test_upgrade_keeps_a_payment_extension_the_merchant_switched_off(): void
    {
        InstalledPlugin::query()->where('vendor', 'weblytic')->whereIn('name', ['wtsstripe', 'wtspaypal'])->delete();
        $this->bundled()->installAll();
        $this->row('wtspaypal')->update(['is_enabled' => false]);

        // The platform upgrade runs installAll again.
        $this->bundled()->installAll();

        $this->assertFalse((bool) $this->row('wtspaypal')->is_enabled, 'a disabled gateway stays off');
        $this->assertTrue((bool) $this->row('wtsstripe')->is_enabled);
    }

    public function test_install_all_installs_and_enables_stripe_and_paypal(): void
    {
        InstalledPlugin::query()->where('vendor', 'weblytic')->whereIn('name', ['wtsstripe', 'wtspaypal'])->delete();

        $done = $this->bundled()->installAll();

        $this->assertSame(['weblytic/wtsstripe', 'weblytic/wtspaypal'], $done);
        foreach (['wtsstripe', 'wtspaypal'] as $name) {
            $row = $this->row($name);
            $this->assertNotNull($row, $name.' should be installed');
            $this->assertTrue((bool) $row->is_enabled, $name.' should be enabled');
        }

        // Second run is a no-op install-wise (still reported ready, no duplicate rows).
        $this->assertSame(['weblytic/wtsstripe', 'weblytic/wtspaypal'], $this->bundled()->installAll());
        $this->assertSame(1, InstalledPlugin::query()->where('vendor', 'weblytic')->where('name', 'wtsstripe')->count());
    }

    public function test_refresh_shipped_from_source_updates_drifted_row_and_is_noop_otherwise(): void
    {
        $this->bundled()->installAll();
        $installer = app(PluginInstaller::class);
        $manifest = app(PluginRegistry::class)->read(
            app(\App\Domain\Plugin\LocalExtensionCatalog::class)->sourcePath('weblytic', 'wtsstripe'),
            false
        );

        // Up to date: nothing to do.
        $this->assertFalse($installer->refreshShippedFromSource('weblytic', 'wtsstripe'));

        // Simulate an older install: version and capabilities differ from the shipped manifest.
        $this->row('wtsstripe')->forceFill(['version' => '0.9.0', 'capabilities' => ['payments.gateway']])->save();

        $this->assertTrue($installer->refreshShippedFromSource('weblytic', 'wtsstripe'));
        $row = $this->row('wtsstripe');
        $this->assertSame($manifest->version, (string) $row->version);
        $this->assertSame(array_values($manifest->capabilities), array_values((array) $row->capabilities));
        $this->assertTrue((bool) $row->is_enabled, 'Refresh keeps the extension enabled.');

        // And now it is current again.
        $this->assertFalse($installer->refreshShippedFromSource('weblytic', 'wtsstripe'));
        // Not installed at all → false, no exception.
        $this->assertFalse($installer->refreshShippedFromSource('weblytic', 'doesnotexist'));
    }

    public function test_apply_installer_keys_saves_stripe_test_keys_in_sandbox_mode(): void
    {
        $this->bundled()->installAll();

        $on = $this->bundled()->applyInstallerKeys([
            'stripe_publishable_key' => 'pk_test_51AbcdefExample',
            'stripe_secret_key' => 'sk_test_51AbcdefExampleSecret',
        ]);

        $this->assertSame(['Stripe'], $on);
        $this->assertSame('sandbox', $this->setting('wtsstripe', 'stripe_mode'));
        $this->assertSame('pk_test_51AbcdefExample', $this->setting('wtsstripe', 'test_publishable_key'));
        $this->assertSame('sk_test_51AbcdefExampleSecret', $this->setting('wtsstripe', 'test_secret_key'));
        $this->assertEmpty($this->setting('wtsstripe', 'live_secret_key'));
    }

    public function test_apply_installer_keys_saves_stripe_live_keys_in_production_mode(): void
    {
        $this->bundled()->installAll();

        $on = $this->bundled()->applyInstallerKeys([
            'stripe_publishable_key' => 'pk_live_51AbcdefExample',
            'stripe_secret_key' => 'rk_live_51AbcdefRestricted',
        ]);

        $this->assertSame(['Stripe'], $on);
        $this->assertSame('production', $this->setting('wtsstripe', 'stripe_mode'));
        $this->assertSame('pk_live_51AbcdefExample', $this->setting('wtsstripe', 'live_publishable_key'));
        $this->assertSame('rk_live_51AbcdefRestricted', $this->setting('wtsstripe', 'live_secret_key'));
    }

    public function test_apply_installer_keys_skips_mismatched_stripe_pair_and_malformed_paypal(): void
    {
        $this->bundled()->installAll();
        $messages = [];

        $on = $this->bundled()->applyInstallerKeys([
            'stripe_publishable_key' => 'pk_test_51AbcdefExample',
            'stripe_secret_key' => 'sk_live_51AbcdefExampleSecret',
            'paypal_client_id' => 'short id!',
            'paypal_secret' => 'not<valid>secret-with-bad-chars',
        ], function (string $line) use (&$messages) {
            $messages[] = $line;
        });

        $this->assertSame([], $on);
        $this->assertEmpty($this->setting('wtsstripe', 'test_secret_key'));
        $this->assertEmpty($this->setting('wtsstripe', 'live_secret_key'));
        $this->assertEmpty($this->setting('wtspaypal', 'test_client_id'));
        $this->assertNotEmpty(array_filter($messages, fn ($m) => str_contains($m, 'Stripe keys skipped')));
        $this->assertNotEmpty(array_filter($messages, fn ($m) => str_contains($m, 'PayPal keys skipped')));
    }

    public function test_apply_installer_keys_saves_paypal_sandbox_and_production(): void
    {
        $this->bundled()->installAll();
        $id = str_repeat('A', 30).'_client';
        $secret = str_repeat('s', 40).'-secret';

        $this->assertSame(['PayPal'], $this->bundled()->applyInstallerKeys(['paypal_client_id' => $id, 'paypal_secret' => $secret]));
        $this->assertSame('sandbox', $this->setting('wtspaypal', 'paypal_mode'));
        $this->assertSame($id, $this->setting('wtspaypal', 'test_client_id'));

        $this->assertSame(['PayPal'], $this->bundled()->applyInstallerKeys([
            'paypal_client_id' => $id, 'paypal_secret' => $secret, 'paypal_mode' => 'production',
        ]));
        $this->assertSame('production', $this->setting('wtspaypal', 'paypal_mode'));
        $this->assertSame($secret, $this->setting('wtspaypal', 'live_secret'));
    }

    public function test_inject_public_deny_adds_apple_pay_rule_to_an_old_block_once(): void
    {
        $old = "<IfModule mod_rewrite.c>\nRewriteEngine On\n# WENTO-DENY-SENSITIVE\n# Published theme/plugin folders must never leak sourcemaps, dotfiles, or scripts.\nRewriteRule ^\\.well-known/ - [L]\nRewriteRule (^|/)\\. - [F,L]\n</IfModule>\n";

        $once = ApacheHtaccess::injectPublicDeny($old);
        $this->assertSame(1, substr_count($once, 'apple-developer-merchantid-domain-association'));
        // The Apple Pay rewrite must come before the generic .well-known pass-through.
        $this->assertLessThan(
            strpos($once, 'RewriteRule ^\\.well-known/ - [L]'),
            strpos($once, 'apple-developer-merchantid-domain-association')
        );
        $this->assertStringContainsString("RewriteCond %{REQUEST_FILENAME} !-f\nRewriteRule ^\\.well-known/apple-developer-merchantid-domain-association$ index.php [L]", $once);

        $this->assertSame($once, ApacheHtaccess::injectPublicDeny($once));

        // A fresh block already carries the rule exactly once and stays unchanged.
        $fresh = ApacheHtaccess::publicDenyBlock();
        $this->assertSame(1, substr_count($fresh, 'apple-developer-merchantid-domain-association'));
        $this->assertSame($fresh, ApacheHtaccess::injectPublicDeny($fresh));
    }

    public function test_apple_pay_domain_file_route(): void
    {
        $url = '/.well-known/apple-developer-merchantid-domain-association';
        $this->get($url)->assertNotFound();

        ShopSetting::put(ApplePayDomainController::SETTING, '7B2270737049644B6579223A2241');
        $response = $this->get($url)->assertOk();
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('7B2270737049644B6579223A2241', $response->getContent());
    }

    public function test_admin_save_refuses_markup_and_stores_or_clears_plain_text(): void
    {
        $admin = Admin::query()->firstOrFail();
        $this->actingAs($admin, 'admin');

        $this->from('/admin/payments')
            ->post('/admin/payments/apple-pay-domain-file', ['content' => '<html><script>x</script></html>'])
            ->assertSessionHasErrors('content');
        $this->assertSame('', trim((string) ShopSetting::get(ApplePayDomainController::SETTING, '')));

        $this->from('/admin/payments')
            ->post('/admin/payments/apple-pay-domain-file', ['content' => "  ABCDEF0123456789  \n"])
            ->assertSessionHasNoErrors();
        $this->assertSame('ABCDEF0123456789', ShopSetting::get(ApplePayDomainController::SETTING));

        $this->from('/admin/payments')
            ->post('/admin/payments/apple-pay-domain-file', ['content' => ''])
            ->assertSessionHasNoErrors();
        $this->get('/.well-known/apple-developer-merchantid-domain-association')->assertNotFound();
    }
}
