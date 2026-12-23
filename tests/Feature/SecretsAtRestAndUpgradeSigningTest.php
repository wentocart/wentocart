<?php

namespace Tests\Feature;

use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Payment\PaymentSettings;
use App\Domain\Platform\Upgrade\UpgradeBackupService;
use App\Domain\Platform\Upgrade\UpgradeSignatureVerifier;
use App\Domain\Settings\ShopSetting;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/**
 * Security: payment gateway secrets are encrypted at rest, and platform upgrade ZIPs carry an
 * Ed25519 signature that is checked before the ZIP is extracted.
 */
class SecretsAtRestAndUpgradeSigningTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $tmpFiles = [];

    private ?string $tmpStorage = null;

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $f) {
            @unlink($f);
        }
        if ($this->tmpStorage !== null) {
            File::deleteDirectory($this->tmpStorage);
        }
        parent::tearDown();
    }

    private function rawConfig(int $id): array
    {
        return json_decode((string) DB::table('payment_methods')->where('id', $id)->value('config'), true);
    }

    // ---------------------------------------------------------------- payment config at rest

    #[Test]
    public function payment_method_secrets_are_encrypted_in_the_database_and_read_back_plain(): void
    {
        $method = PaymentMethod::query()->create([
            'code' => 'paypal-test',
            'name' => 'PayPal',
            'driver' => 'paypal',
            'config' => [
                'client_id' => 'public-client-id',
                'secret' => 'paypal-client-secret-123',
                'key_secret' => 'rzp-key-secret-456',
                'webhook_secret' => 'whsec_789',
                'sandbox' => true,
                'extension' => 'acme/pay',
            ],
        ]);

        $raw = $this->rawConfig($method->id);
        $this->assertSame('public-client-id', $raw['client_id']);
        $this->assertSame('acme/pay', $raw['extension']);
        $this->assertTrue($raw['sandbox']);
        foreach (['secret' => 'paypal-client-secret-123', 'key_secret' => 'rzp-key-secret-456', 'webhook_secret' => 'whsec_789'] as $k => $plain) {
            $this->assertNotSame($plain, $raw[$k]);
            $this->assertStringNotContainsString($plain, (string) DB::table('payment_methods')->where('id', $method->id)->value('config'));
            $this->assertSame($plain, Crypt::decryptString($raw[$k]));
        }

        $fresh = PaymentMethod::query()->findOrFail($method->id);
        $this->assertSame('paypal-client-secret-123', $fresh->config['secret']);
        $this->assertSame('paypal-client-secret-123', PaymentSettings::paypalSecret($fresh->config));
        $this->assertSame('rzp-key-secret-456', PaymentSettings::razorpaySecret($fresh->config));

        // JSON-path queries on non-secret keys keep working (extension enable/disable).
        $this->assertSame(1, PaymentMethod::query()->where('config->extension', 'acme/pay')->count());

        // Re-saving does not double-encrypt.
        $fresh->name = 'PayPal 2';
        $fresh->config = array_merge($fresh->config, ['client_id' => 'changed']);
        $fresh->save();
        $this->assertSame('paypal-client-secret-123', PaymentMethod::query()->findOrFail($method->id)->config['secret']);
    }

    #[Test]
    public function legacy_plaintext_payment_config_still_reads_and_migration_encrypts_it_idempotently(): void
    {
        $id = DB::table('payment_methods')->insertGetId([
            'code' => 'legacy-rzp',
            'name' => 'Razorpay',
            'driver' => 'razorpay',
            'is_enabled' => true,
            'position' => 0,
            'config' => json_encode(['key_id' => 'rzp_live_abc', 'key_secret' => 'legacy-plain-secret', 'nested' => ['api_key' => 'nested-key']]),
        ]);

        // Before the migration: plaintext still reads.
        $this->assertSame('legacy-plain-secret', PaymentMethod::query()->findOrFail($id)->config['key_secret']);

        // The 1.1.0 upgrade patch encrypts it (Laravel migrations are not shipped).
        $patch = new \Database\Upgrades\V1_1_0_EncryptPaymentMethodSecrets;
        $patch->up();
        $after = $this->rawConfig($id);
        $this->assertSame('rzp_live_abc', $after['key_id']);
        $this->assertNotSame('legacy-plain-secret', $after['key_secret']);
        $this->assertNotSame('nested-key', $after['nested']['api_key']);
        $this->assertSame('nested-key', PaymentMethod::query()->findOrFail($id)->config['nested']['api_key']);

        // Idempotent: a second run leaves the ciphertext alone.
        $patch->up();
        $this->assertSame($after, $this->rawConfig($id));
        $this->assertSame('legacy-plain-secret', PaymentMethod::query()->findOrFail($id)->config['key_secret']);
    }

    // ---------------------------------------------------------------- upgrade signatures

    /** @return array{0: string, 1: string} [secretKey, publicKeyBase64] */
    private function keyPair(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return [sodium_crypto_sign_secretkey($pair), base64_encode(sodium_crypto_sign_publickey($pair))];
    }

    private function makeZip(array $files = ['README.txt' => 'hello']): string
    {
        $path = tempnam(sys_get_temp_dir(), 'wento-upg-').'.zip';
        $this->tmpFiles[] = $path;
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $body) {
            $zip->addFromString($name, $body);
        }
        $zip->close();

        return $path;
    }

    private function sign(string $zip, string $secretKey): string
    {
        $msg = UpgradeSignatureVerifier::message(hash_file('sha256', $zip));

        return base64_encode(sodium_crypto_sign_detached($msg, $secretKey));
    }

    #[Test]
    public function valid_signature_is_accepted(): void
    {
        [$sk, $pk] = $this->keyPair();
        [, $otherPk] = $this->keyPair();
        config(['wento.upgrade.public_keys' => [$otherPk, $pk], 'wento.upgrade.require_signature' => true]);
        $zip = $this->makeZip();

        $result = app(UpgradeSignatureVerifier::class)->verify($zip, $this->sign($zip, $sk));

        $this->assertSame('verified', $result['status']);
        $this->assertSame(1, $result['key_index']);
    }

    #[Test]
    public function signature_made_by_the_build_script_tool_verifies(): void
    {
        $dir = sys_get_temp_dir().'/wento-sign-'.uniqid();
        mkdir($dir);
        $keyFile = $dir.'/release.key';
        $out = [];
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('package/release-signing.php')).' keygen '.escapeshellarg($keyFile), $out, $code);
        $this->assertSame(0, $code);
        // Windows has no POSIX permission bits (chmod 0600 reads back as 0666).
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame('0600', substr(sprintf('%o', fileperms($keyFile)), -4));
        }
        $pk = trim((string) end($out));
        $zip = $this->makeZip();
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('package/release-signing.php')).' sign '.escapeshellarg($keyFile).' '.escapeshellarg($zip), $o2, $code);
        $this->assertSame(0, $code);
        $this->tmpFiles[] = $zip.'.sig';
        $this->tmpFiles[] = $keyFile;

        config(['wento.upgrade.public_keys' => [$pk], 'wento.upgrade.require_signature' => true]);
        $this->assertSame('verified', app(UpgradeSignatureVerifier::class)->verify($zip, (string) file_get_contents($zip.'.sig'))['status']);
        @rmdir($dir);
    }

    #[Test]
    public function tampered_zip_is_refused_even_when_signatures_are_not_required(): void
    {
        [$sk, $pk] = $this->keyPair();
        config(['wento.upgrade.public_keys' => [$pk], 'wento.upgrade.require_signature' => false]);
        $zip = $this->makeZip();
        $sig = $this->sign($zip, $sk);
        file_put_contents($zip, 'tampered', FILE_APPEND);

        $this->expectException(RuntimeException::class);
        app(UpgradeSignatureVerifier::class)->verify($zip, $sig);
    }

    #[Test]
    public function signature_from_an_untrusted_key_is_refused(): void
    {
        [, $pk] = $this->keyPair();
        [$otherSk] = $this->keyPair();
        config(['wento.upgrade.public_keys' => [$pk], 'wento.upgrade.require_signature' => false]);
        $zip = $this->makeZip();

        $this->expectException(RuntimeException::class);
        app(UpgradeSignatureVerifier::class)->verify($zip, $this->sign($zip, $otherSk));
    }

    #[Test]
    public function malformed_signature_is_refused(): void
    {
        [, $pk] = $this->keyPair();
        config(['wento.upgrade.public_keys' => [$pk], 'wento.upgrade.require_signature' => false]);

        $this->expectException(RuntimeException::class);
        app(UpgradeSignatureVerifier::class)->verify($this->makeZip(), 'not-a-signature');
    }

    #[Test]
    public function unsigned_zip_is_allowed_when_not_required_and_refused_when_required(): void
    {
        [, $pk] = $this->keyPair();
        $zip = $this->makeZip();

        config(['wento.upgrade.public_keys' => [$pk], 'wento.upgrade.require_signature' => false]);
        $this->assertSame('unsigned', app(UpgradeSignatureVerifier::class)->verify($zip, null)['status']);

        config(['wento.upgrade.require_signature' => true]);
        try {
            app(UpgradeSignatureVerifier::class)->verify($zip, null);
            $this->fail('Unsigned ZIP must be refused when signatures are required.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('signed', $e->getMessage());
        }
    }

    private function prepareUpload(): void
    {
        $this->seed();
        $admin = Admin::query()->firstOrFail();
        $this->assertTrue($admin->isSuperAdmin());
        $this->actingAs($admin, 'admin');
        ShopSetting::put('advanced.maintenance', true);
        // Isolated storage with one safety backup, so the upgrade gate opens without touching the real storage/.
        $this->tmpStorage = sys_get_temp_dir().'/wento-upg-storage-'.uniqid();
        File::ensureDirectoryExists($this->tmpStorage.'/app/upgrades/backups/b1');
        // The gate wants a recent backup with a database copy (and the shop files for zip upgrades).
        File::put($this->tmpStorage.'/app/upgrades/backups/b1/database.sql', 'SELECT 1;');
        File::put($this->tmpStorage.'/app/upgrades/backups/b1/core.zip', 'zip');
        File::put($this->tmpStorage.'/app/upgrades/backups/b1/manifest.json', json_encode([
            'id' => 'b1',
            'created_at' => now()->toIso8601String(),
            'database_file' => 'database.sql',
            'database_bytes' => 9,
            'core_file' => 'core.zip',
            'core_bytes' => 3,
        ]));
        $this->app->useStoragePath($this->tmpStorage);
        $this->assertNotSame([], app(UpgradeBackupService::class)->listBackups());
    }

    #[Test]
    public function upload_route_refuses_a_badly_signed_zip_before_extracting_it(): void
    {
        $this->prepareUpload();
        [$sk, $pk] = $this->keyPair();
        config(['wento.upgrade.public_keys' => [$pk], 'wento.upgrade.require_signature' => false]);
        // A ZIP without core would fail later with "config/wento.php not found"; the signature check must come first.
        $zip = $this->makeZip();
        $sig = $this->sign($zip, $sk);
        file_put_contents($zip, 'x', FILE_APPEND);

        $this->post('/admin/platform-upgrade/upload', [
            'package' => new UploadedFile($zip, 'release.zip', 'application/zip', null, true),
            'signature' => UploadedFile::fake()->createWithContent('release.zip.sig', $sig),
            'confirm_backups' => '1',
        ])->assertRedirect()->assertSessionHas('error', fn ($m) => str_contains($m, 'signature is not valid'));
    }

    #[Test]
    public function upload_route_refuses_unsigned_zip_when_required_and_passes_it_on_when_not(): void
    {
        $this->prepareUpload();
        [, $pk] = $this->keyPair();
        $zip = $this->makeZip();

        config(['wento.upgrade.public_keys' => [$pk], 'wento.upgrade.require_signature' => true]);
        $this->post('/admin/platform-upgrade/upload', [
            'package' => new UploadedFile($zip, 'release.zip', 'application/zip', null, true),
            'confirm_backups' => '1',
        ])->assertSessionHas('error', fn ($m) => str_contains($m, 'only installs signed'));

        // Not required: signature step passes, and the (core-less) ZIP fails at the next step.
        config(['wento.upgrade.require_signature' => false]);
        $this->post('/admin/platform-upgrade/upload', [
            'package' => new UploadedFile($zip, 'release.zip', 'application/zip', null, true),
            'confirm_backups' => '1',
        ])->assertSessionHas('error', fn ($m) => str_contains($m, 'config/wento.php not found'));
    }

    #[Test]
    public function remote_upgrade_checks_the_sidecar_signature(): void
    {
        $this->prepareUpload();
        [$sk, $pk] = $this->keyPair();
        [$otherSk] = $this->keyPair();
        config([
            'wento.upgrade.public_keys' => [$pk],
            'wento.upgrade.require_signature' => false,
            'wento.marketplace.releases_url' => 'https://releases.example.test/feed',
        ]);
        $zip = $this->makeZip();
        $bytes = (string) file_get_contents($zip);
        Http::fake([
            'https://releases.example.test/feed' => Http::response(['releases' => [[
                'version' => '9.9.9', 'download_url' => 'https://releases.example.test/r.zip',
            ]]]),
            'https://releases.example.test/r.zip.sig' => Http::response($this->sign($zip, $otherSk)),
            'https://releases.example.test/r.zip' => Http::response($bytes),
        ]);

        $this->post('/admin/platform-upgrade/remote', ['version' => '9.9.9', 'confirm_backups' => '1'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'signature is not valid'));
    }
}
