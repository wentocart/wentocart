<?php

namespace Tests\Feature;

use App\Domain\Ai\AiSettings;
use App\Domain\Auth\SocialLogin;
use App\Domain\Payment\Drivers\StripeGateway;
use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\Models\InstalledPlugin;
use App\Domain\Plugin\Models\PluginSetting;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\Support\PluginSettings;
use App\Domain\Settings\MailRuntime;
use App\Domain\Settings\Models\Setting;
use App\Domain\Settings\ObjectStorageSettings;
use App\Domain\Settings\SearchCatalogSettings;
use App\Domain\Settings\SecretSettings;
use App\Domain\Settings\ShopSetting;
use App\Models\Admin;
use Aws\S3\S3Client;
use Database\Upgrades\V1_1_0_EncryptSecretSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Security: secret shop settings and extension credentials are stored encrypted with APP_KEY
 * (settings / plugin_settings), and every reader still gets the plain value.
 */
class SecretSettingsAtRestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->forgetSettingsMemo();
    }

    private function forgetSettingsMemo(): void
    {
        Cache::forget('wento.settings');
        $memo = new \ReflectionProperty(Setting::class, 'requestMemo');
        $memo->setValue(null, null);
    }

    private function raw(string $key): ?string
    {
        $v = DB::table('settings')->where('key', $key)->value('value');

        return $v === null ? null : (string) $v;
    }

    /** Stored value of a setting, global or store-scoped (`shop.N.key`) after seeding. */
    private function rawScoped(string $key): ?string
    {
        $v = DB::table('settings')
            ->where(fn ($q) => $q->where('key', $key)->orWhere('key', 'like', 'shop.%.'.$key))
            ->orderByDesc('id')->value('value');

        return $v === null ? null : (string) $v;
    }

    /** @return array<string, array{string}> */
    public static function secretKeys(): array
    {
        return [
            'stripe secret' => ['payments.stripe_secret_key'],
            'paypal secret' => ['payments.paypal.secret'],
            'razorpay key secret' => ['payments.razorpay.key_secret'],
            'twilio token' => ['auth.sms_twilio_token'],
            'storage secret' => ['storage.secret'],
            'algolia api key' => ['search.algolia_api_key'],
            'meilisearch key' => ['search.meilisearch_key'],
            'elasticsearch password' => ['search.elasticsearch_pass'],
            'social login secret' => ['customers.social.google.secret'],
        ];
    }

    #[Test]
    #[DataProvider('secretKeys')]
    public function secret_setting_is_encrypted_in_the_database_and_read_back_plain(string $key): void
    {
        ShopSetting::put($key, 'plain-'.$key);

        $raw = $this->raw($key);
        $this->assertNotNull($raw);
        $this->assertStringNotContainsString('plain-', $raw);
        $this->assertSame('plain-'.$key, Crypt::decryptString($raw));

        $this->assertSame('plain-'.$key, ShopSetting::get($key));
        // The cache holds the stored (encrypted) value; a fresh read still decrypts.
        $this->forgetSettingsMemo();
        $this->assertSame('plain-'.$key, ShopSetting::get($key));
        $this->assertSame('plain-'.$key, ShopSetting::get($key));
    }

    #[Test]
    #[DataProvider('secretKeys')]
    public function legacy_plaintext_rows_still_read(string $key): void
    {
        DB::table('settings')->insert(['key' => $key, 'value' => 'legacy-plain', 'created_at' => now(), 'updated_at' => now()]);
        $this->forgetSettingsMemo();

        $this->assertSame('legacy-plain', ShopSetting::get($key));
    }

    #[Test]
    public function store_scoped_secret_settings_are_encrypted_too(): void
    {
        Setting::setValue('shop.3.payments.stripe_secret_key', 'sk_store_3');
        Setting::setValue('group.2.storage.secret', 'group-secret');

        $this->assertSame('sk_store_3', Crypt::decryptString((string) $this->raw('shop.3.payments.stripe_secret_key')));
        $this->assertSame('group-secret', Crypt::decryptString((string) $this->raw('group.2.storage.secret')));
        $this->assertSame('sk_store_3', Setting::getValue('shop.3.payments.stripe_secret_key'));
    }

    #[Test]
    public function non_secret_settings_stay_plain(): void
    {
        foreach ([
            'search.algolia_app_id' => 'APPID123',
            'payments.razorpay.key_id' => 'rzp_live_public',
            'storage.key' => 'AKIAEXAMPLE',
            'auth.login_email_password' => '1',
            'api.integration.one_token_per_admin' => '1',
            'api.require_storefront_key' => '0',
            'shop_name' => 'My Shop',
        ] as $key => $value) {
            ShopSetting::put($key, $value);
            $this->assertSame($value, $this->raw($key), $key);
            $this->assertSame($value, ShopSetting::get($key), $key);
        }
        $this->assertFalse(SecretSettings::isSecretPluginKey('test_publishable_key'));
        $this->assertFalse(SecretSettings::isSecretPluginKey('live_client_key'));
        $this->assertFalse(SecretSettings::isSecretPluginKey('public_key'));
        $this->assertFalse(SecretSettings::isSecretPluginKey('salt_index'));
        $this->assertFalse(SecretSettings::isSecretPluginKey('client_id'));
    }

    #[Test]
    public function values_encrypted_by_their_writers_are_not_encrypted_twice(): void
    {
        MailRuntime::save([
            'mailer' => 'smtp', 'host' => 'smtp.example.test', 'port' => 587,
            'encryption' => 'tls', 'username' => 'u', 'from_address' => 'a@example.test',
            'from_name' => 'Shop', 'password' => 'smtp-pass',
        ]);
        $this->assertSame('smtp-pass', Crypt::decryptString((string) $this->raw('mail.password')));
        $this->assertSame('smtp-pass', MailRuntime::password());

        SocialLogin::putSecret('google', 'g-secret');
        $this->assertSame('g-secret', Crypt::decryptString((string) $this->raw('customers.social.google.secret')));
        $this->assertSame('g-secret', SocialLogin::secret('google'));
    }

    #[Test]
    public function upgrade_patch_encrypts_existing_rows_once(): void
    {
        $now = now();
        DB::table('settings')->insert([
            ['key' => 'payments.stripe_secret_key', 'value' => 'sk_live_old', 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'storage.secret', 'value' => 'old-storage', 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'search.algolia_app_id', 'value' => 'APPID', 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'mail.password', 'value' => Crypt::encryptString('already'), 'created_at' => $now, 'updated_at' => $now],
        ]);
        $plugin = $this->installedPlugin();
        DB::table('plugin_settings')->insert([
            ['plugin_id' => $plugin->id, 'key' => 'access_token', 'value' => json_encode('APP_USR-old'), 'created_at' => $now, 'updated_at' => $now],
            ['plugin_id' => $plugin->id, 'key' => 'public_key', 'value' => json_encode('APP_USR-public'), 'created_at' => $now, 'updated_at' => $now],
        ]);
        $mailBefore = $this->raw('mail.password');

        (new V1_1_0_EncryptSecretSettings)->up();

        $stripe = (string) $this->raw('payments.stripe_secret_key');
        $this->assertSame('sk_live_old', Crypt::decryptString($stripe));
        $this->assertSame('old-storage', Crypt::decryptString((string) $this->raw('storage.secret')));
        $this->assertSame('APPID', $this->raw('search.algolia_app_id'));
        $this->assertSame($mailBefore, $this->raw('mail.password'));
        $token = (string) DB::table('plugin_settings')->where('key', 'access_token')->value('value');
        $this->assertSame('APP_USR-old', Crypt::decryptString((string) json_decode($token, true)));
        $this->assertSame(json_encode('APP_USR-public'), DB::table('plugin_settings')->where('key', 'public_key')->value('value'));

        // Second run changes nothing.
        $this->assertSame(0, SecretSettings::encryptExistingRows());
        $this->assertSame($stripe, $this->raw('payments.stripe_secret_key'));

        $this->forgetSettingsMemo();
        $this->assertSame('sk_live_old', ShopSetting::get('payments.stripe_secret_key'));
        $this->assertSame('already', MailRuntime::password());
    }

    #[Test]
    public function extension_credentials_are_encrypted_and_read_back_plain(): void
    {
        $plugin = $this->installedPlugin();
        $settings = new PluginSettings($this->manifest());

        $settings->set('access_token', 'APP_USR-secret-token');
        $settings->set('public_key', 'APP_USR-public');

        $raw = (string) DB::table('plugin_settings')->where('plugin_id', $plugin->id)->where('key', 'access_token')->value('value');
        $this->assertStringNotContainsString('APP_USR-secret-token', $raw);
        $this->assertSame('APP_USR-secret-token', Crypt::decryptString((string) json_decode($raw, true)));
        $this->assertSame(json_encode('APP_USR-public'), DB::table('plugin_settings')->where('key', 'public_key')->value('value'));

        $this->assertSame('APP_USR-secret-token', $settings->get('access_token'));
        $this->assertSame('APP_USR-public', $settings->get('public_key'));
        // Raw model reads (admin Host page, extension settings stores) get the plain JSON too.
        $row = PluginSetting::query()->where('plugin_id', $plugin->id)->where('key', 'access_token')->first();
        $this->assertSame(json_encode('APP_USR-secret-token'), $row->value);

        // Legacy plaintext row still reads.
        DB::table('plugin_settings')->insert(['plugin_id' => $plugin->id, 'key' => 'api_key', 'value' => json_encode('legacy-key'), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('legacy-key', $settings->get('api_key'));
    }

    #[Test]
    public function stripe_driver_and_storage_disk_get_the_plain_secret(): void
    {
        ShopSetting::put('payments.stripe_secret_key', 'sk_test_plain');
        $gateway = app(StripeGateway::class);
        $method = new \ReflectionMethod($gateway, 'secretKey');
        $this->assertSame('sk_test_plain', $method->invoke($gateway));

        if (! class_exists(S3Client::class)) {
            $this->markTestSkipped('AWS SDK not installed.');
        }
        config(['filesystems.disks.object' => null]);
        ShopSetting::put('storage.driver', 's3');
        ShopSetting::put('storage.bucket', 'bucket');
        ShopSetting::put('storage.secret', 'aws-secret-plain');
        ObjectStorageSettings::bootDisk();
        $this->assertSame('aws-secret-plain', config('filesystems.disks.object.secret'));
    }

    #[Test]
    public function admin_settings_round_trip_keeps_the_secret(): void
    {
        $this->seed();
        $this->actingAs(Admin::query()->first(), 'admin');

        $this->post('/admin/store/community', ['key' => 'sms_twilio_token', 'value' => 'twilio-secret'])->assertRedirect();
        $this->assertSame('twilio-secret', Crypt::decryptString((string) $this->rawScoped('auth.sms_twilio_token')));
        // Blank (masked) value keeps the stored token.
        $this->post('/admin/store/community', ['key' => 'sms_twilio_token', 'value' => ''])->assertRedirect();
        $this->assertSame('twilio-secret', ShopSetting::get('auth.sms_twilio_token'));

        // The search settings screen shows the plain key (not ciphertext) and echoes it back on save.
        ShopSetting::put('search.meilisearch_key', 'meili-master');
        $payload = SearchCatalogSettings::payload();
        $this->assertSame('meili-master', $payload['meilisearch_key']);
        $this->put('/admin/search-settings', [
            'default_sort' => $payload['default_sort'],
            'per_page' => $payload['per_page'],
            'suggestions' => true,
            'typo_tolerance' => true,
            'recently_viewed' => true,
            'wishlist_enabled' => true,
            'meilisearch_key' => $payload['meilisearch_key'],
        ])->assertSessionHasNoErrors();
        $raw = (string) $this->rawScoped('search.meilisearch_key');
        $this->assertSame('meili-master', Crypt::decryptString($raw));
        $this->assertSame('meili-master', ShopSetting::get('search.meilisearch_key'));
    }

    #[Test]
    public function legacy_ai_api_key_moves_into_connections_encrypted(): void
    {
        DB::table('settings')->insert(['key' => 'ai.api_key', 'value' => 'sk-legacy-ai', 'created_at' => now(), 'updated_at' => now()]);
        $this->forgetSettingsMemo();

        AiSettings::activeId();

        $connections = (string) $this->raw('ai.connections');
        $this->assertStringNotContainsString('sk-legacy-ai', $connections);
    }

    private function manifest(): PluginManifest
    {
        return PluginManifest::fromArray([
            'vendor' => 'acme',
            'name' => 'mpago',
            'display_name' => 'Mercado Pago',
            'version' => '1.0.0',
            'author' => 'test',
            'type' => 'safe',
            'description' => 'test',
            'capabilities' => [Capabilities::SETTINGS],
        ], sys_get_temp_dir(), false);
    }

    private function installedPlugin(): InstalledPlugin
    {
        return InstalledPlugin::query()->firstOrCreate(
            ['vendor' => 'acme', 'name' => 'mpago'],
            ['display_name' => 'Mercado Pago', 'version' => '1.0.0', 'author' => 'test', 'description' => 'test',
                'type' => 'safe', 'capabilities' => [Capabilities::SETTINGS], 'hooks' => [], 'is_bundled' => false,
                'is_enabled' => true, 'path' => sys_get_temp_dir()],
        );
    }
}
