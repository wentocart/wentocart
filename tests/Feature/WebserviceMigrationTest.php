<?php

namespace Tests\Feature;

use App\Domain\Auth\CustomerLoginFailed;
use App\Domain\Auth\CustomerPasswordLogin;
use App\Domain\Auth\LegacyPasswords;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\UrlRedirect;
use App\Domain\Catalog\Models\UrlRewrite;
use App\Domain\Customer\Models\Customer;
use App\Domain\Ops\Models\WebserviceKey;
use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\Support\ModuleBuses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * 1.1.0: what a shop-migration extension needs from the web service: product images sent
 * as files, customers with their old password hashes (no welcome email), and redirects.
 */
class WebserviceMigrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        ModuleBuses::flush();
    }

    protected function tearDown(): void
    {
        ModuleBuses::flush();
        parent::tearDown();
    }

    public function test_product_images_can_be_sent_as_a_file_or_base64(): void
    {
        $key = $this->key(['catalog.read', 'catalog.write']);
        $product = $this->product('MIG-IMG');
        $png = $this->png();

        $this->withToken($key)->post('/api/v1/ws/products/'.$product->id.'/images', [
            'file' => UploadedFile::fake()->createWithContent('cover.png', $png),
            'is_cover' => 1,
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->withToken($key)->postJson('/api/v1/ws/products/'.$product->id.'/images', [
            'content' => base64_encode($png), 'filename' => 'side.png', 'alt' => 'Side view',
        ])->assertCreated();
        $this->withToken($key)->postJson('/api/v1/ws/products/'.$product->id.'/images', [
            'content' => 'data:image/png;base64,'.base64_encode($png),
        ])->assertCreated();

        $this->assertSame(3, $product->images()->count());
        $this->assertNotNull($product->fresh()->cover_path);

        $this->withToken($key)->postJson('/api/v1/ws/products/'.$product->id.'/images', ['content' => base64_encode('not an image')])->assertStatus(422);
        $this->withToken($key)->postJson('/api/v1/ws/products/'.$product->id.'/images', ['content' => '***'])->assertStatus(422);
        $this->withToken($key)->postJson('/api/v1/ws/products/'.$product->id.'/images', ['content' => base64_encode($png), 'url' => 'https://cdn.example.com/a.png'])
            ->assertStatus(422)->assertJsonPath('error', 'Send one of file, content or url.');
        $this->withToken($key)->postJson('/api/v1/ws/products/'.$product->id.'/images', [])->assertStatus(422);
        $this->assertSame(3, $product->images()->count());
    }

    public function test_imported_customer_signs_in_once_with_the_old_password_then_it_is_a_normal_password(): void
    {
        Mail::fake();
        $key = $this->key(['customers.read', 'customers.write']);
        $oldHash = password_hash('OldShopPass1', PASSWORD_BCRYPT);

        $created = $this->withToken($key)->postJson('/api/v1/ws/customers', [
            'email' => 'moved@example.test', 'first_name' => 'Moved', 'last_name' => 'Buyer',
            'password_hash' => $oldHash, 'password_scheme' => 'bcrypt',
            'email_verified' => true, 'send_welcome_email' => false,
        ])->assertCreated();
        $this->assertArrayNotHasKey('legacy_password', $created->json('data'));
        Mail::assertNothingSent();

        $customer = Customer::query()->where('email', 'moved@example.test')->firstOrFail();
        $this->assertNotNull($customer->email_verified_at);
        $this->assertSame('bcrypt:'.$oldHash, $customer->legacy_password);

        try {
            CustomerPasswordLogin::attempt('moved@example.test', 'wrong-password', '10.0.0.1');
            $this->fail('A wrong password must not sign in.');
        } catch (CustomerLoginFailed) {
        }
        $this->assertNotNull($customer->fresh()->legacy_password);

        $result = CustomerPasswordLogin::attempt('moved@example.test', 'OldShopPass1', '10.0.0.2');
        $this->assertSame($customer->id, $result['customer']->id);
        $fresh = $customer->fresh();
        $this->assertNull($fresh->legacy_password, 'the imported hash is used once');
        $this->assertTrue(password_verify('OldShopPass1', $fresh->password));
        $this->assertNotSame($oldHash, $fresh->password);
        CustomerPasswordLogin::attempt('moved@example.test', 'OldShopPass1', '10.0.0.3');

        // A new password (reset, account page) retires an imported hash that was never used.
        $other = $this->withToken($key)->postJson('/api/v1/ws/customers', [
            'email' => 'second@example.test', 'name' => 'Second',
            'password_hash' => password_hash('Legacy2', PASSWORD_BCRYPT), 'password_scheme' => 'bcrypt', 'send_welcome_email' => false,
        ])->assertCreated();
        $second = Customer::query()->findOrFail($other->json('data.id'));
        $second->forceFill(['password' => 'BrandNew9!'])->save();
        $this->assertNull($second->fresh()->legacy_password);
        $this->expectException(CustomerLoginFailed::class);
        CustomerPasswordLogin::attempt('second@example.test', 'Legacy2', '10.0.0.4');
    }

    public function test_customer_import_validates_scheme_and_still_welcomes_by_default(): void
    {
        Mail::fake();
        $key = $this->key(['customers.write']);
        $this->withToken($key)->postJson('/api/v1/ws/customers', ['email' => 'x@example.test', 'password_hash' => 'abc', 'password_scheme' => 'rot13'])
            ->assertStatus(422);
        $this->withToken($key)->postJson('/api/v1/ws/customers', ['email' => 'y@example.test', 'password_hash' => 'abc'])
            ->assertStatus(422);
        $this->withToken($key)->postJson('/api/v1/ws/customers', ['email' => 'welcome@example.test', 'name' => 'Welcome'])->assertCreated();
        $this->assertNull(Customer::query()->where('email', 'welcome@example.test')->value('email_verified_at'));
    }

    public function test_built_in_password_formats_of_other_platforms(): void
    {
        // PrestaShop 1.7+ / Bagisto / Laravel
        $this->assertTrue(LegacyPasswords::verify('bcrypt', password_hash('secret', PASSWORD_BCRYPT), 'secret'));
        // WordPress / WooCommerce before 6.8 (phpass reference vector)
        $this->assertTrue(LegacyPasswords::verify('phpass', '$P$9IQRaTwmfeRo7ud9Fh4E2PdI0S3r.L0', 'test12345'));
        $this->assertFalse(LegacyPasswords::verify('phpass', '$P$9IQRaTwmfeRo7ud9Fh4E2PdI0S3r.L0', 'test1234'));
        // WordPress 6.8+
        $wp = '$wp'.password_hash(base64_encode(hash_hmac('sha384', 'wp pass', 'wp-sha384', true)), PASSWORD_BCRYPT);
        $this->assertTrue(LegacyPasswords::verify('wordpress', $wp, 'wp pass'));
        $this->assertFalse(LegacyPasswords::verify('wordpress', $wp, 'wp pas'));
        // PrestaShop 1.6
        $this->assertTrue(LegacyPasswords::verify('prestashop_md5', 'COOKIEKEY123:'.md5('COOKIEKEY123'.'ps16pass'), 'ps16pass'));
        $this->assertFalse(LegacyPasswords::verify('prestashop_md5', 'COOKIEKEY123:'.md5('COOKIEKEY123'.'ps16pass'), 'nope'));
        // Magento 2 (sha256 v1, md5 v0)
        $this->assertTrue(LegacyPasswords::verify('magento2', hash('sha256', 'SALTsalt'.'m2pass').':SALTsalt:1', 'm2pass'));
        $this->assertTrue(LegacyPasswords::verify('magento2', md5('s0'.'m2old').':s0:0', 'm2old'));
        $this->assertFalse(LegacyPasswords::verify('magento2', hash('sha256', 'SALTsalt'.'m2pass').':SALTsalt:1', 'm2'));
        // Odoo (passlib pbkdf2_sha512)
        $salt = random_bytes(16);
        $ab64 = fn (string $b) => rtrim(strtr(base64_encode($b), '+', '.'), '=');
        $odoo = '$pbkdf2-sha512$25000$'.$ab64($salt).'$'.$ab64(hash_pbkdf2('sha512', 'odoo pass', $salt, 25000, 64, true));
        $this->assertTrue(LegacyPasswords::verify('odoo_pbkdf2', $odoo, 'odoo pass'));
        $this->assertFalse(LegacyPasswords::verify('odoo_pbkdf2', $odoo, 'odoo'));
        // Unknown scheme, junk hashes
        $this->assertFalse(LegacyPasswords::verify('nope', 'x', 'x'));
        $this->assertFalse(LegacyPasswords::verify('magento2', 'garbage', 'x'));
    }

    public function test_extensions_add_password_formats_only_with_the_certified_capability(): void
    {
        $plain = PluginManifest::fromArray(['vendor' => 'acme', 'name' => 'mig', 'version' => '1.0.0', 'capabilities' => []], sys_get_temp_dir());
        try {
            ModuleBuses::passwordScheme($plain, 'acme_sha1', fn () => true);
            $this->fail('A scheme needs auth.password.legacy.');
        } catch (InvalidArgumentException) {
        }

        $certified = PluginManifest::fromArray([
            'vendor' => 'acme', 'name' => 'mig', 'version' => '1.0.0', 'type' => 'certified',
            'capabilities' => [Capabilities::AUTH_PASSWORD_LEGACY],
        ], sys_get_temp_dir());
        $this->assertContains(Capabilities::AUTH_PASSWORD_LEGACY, Capabilities::CERTIFIED);
        try {
            ModuleBuses::passwordScheme($certified, 'bcrypt', fn () => true);
            $this->fail('Built-in schemes cannot be replaced.');
        } catch (InvalidArgumentException) {
        }
        ModuleBuses::passwordScheme($certified, 'acme_sha1', fn (string $hash, string $password) => hash_equals($hash, sha1('pepper'.$password)));

        $this->assertContains('acme_sha1', LegacyPasswords::schemes());
        $this->assertTrue(LegacyPasswords::verify('acme_sha1', sha1('pepper'.'pw'), 'pw'));
        $this->assertFalse(LegacyPasswords::verify('acme_sha1', sha1('pepper'.'pw'), 'px'));
    }

    public function test_redirects_from_old_addresses_single_batch_and_by_entity_id(): void
    {
        $key = $this->key(['catalog.read', 'catalog.write']);
        $product = $this->product('MIG-RED');
        $path = trim((string) UrlRewrite::query()->where('entity_type', 'product')->where('entity_id', $product->id)->value('request_path'), '/');

        $this->withToken($key)->postJson('/api/v1/ws/redirects', ['from' => 'https://old-shop.example.com/12-blue-shirt.html', 'to' => '/'.$path])
            ->assertCreated()->assertJsonPath('data.from', '/12-blue-shirt.html')->assertJsonPath('data.to', '/'.$path);
        $this->withToken($key)->postJson('/api/v1/ws/redirects', ['from' => '/12-blue-shirt.html', 'to_type' => 'product', 'to_id' => $product->id])
            ->assertOk()->assertJsonPath('status', 'updated');

        $batch = $this->withToken($key)->postJson('/api/v1/ws/redirects', ['redirects' => [
            ['from' => '/index.php?id_product=12&controller=product', 'to' => '/'.$path],
            ['from' => '/old-category', 'to' => 'https://evil.example/x'],
            ['from' => '/old-missing', 'to' => '/no-such-page-anywhere'],
            ['from' => '/'.$path, 'to' => '/'],
            ['from' => '/old-ghost', 'to_type' => 'product', 'to_id' => 999999],
            ['from' => '/content/4-about-us', 'to' => '/'],
        ]])->assertOk();
        $this->assertSame(['saved' => 1, 'failed' => 5], $batch->json('meta'));
        $errors = collect($batch->json('data'))->map(fn ($r) => isset($r['errors']) ? collect($r['errors'])->flatten()->first() : 'ok')->all();
        $this->assertStringContainsString('without ?query', $errors[0]);
        $this->assertStringContainsString('only point to pages on this shop', $errors[1]);
        $this->assertStringContainsString('no page at', $errors[2]);
        $this->assertStringContainsString('is a live page', $errors[3]);
        $this->assertStringContainsString('no storefront address', $errors[4]);
        $this->assertSame('ok', $errors[5]);

        $list = $this->withToken($key)->getJson('/api/v1/ws/redirects')->assertOk();
        $this->assertSame(2, $list->json('meta.total'));
        $this->get('/12-blue-shirt.html')->assertStatus(301)->assertRedirectContains($path);

        $id = UrlRedirect::query()->where('from_path', 'content/4-about-us')->value('id');
        $this->withToken($key)->deleteJson('/api/v1/ws/redirects/'.$id)->assertOk();
        $this->assertSame(1, UrlRedirect::query()->count());

        $read = $this->key(['catalog.read']);
        $this->withToken($read)->postJson('/api/v1/ws/redirects', ['from' => '/a', 'to' => '/'])->assertStatus(403);
        $this->withToken($key)->postJson('/api/v1/ws/redirects', ['redirects' => array_fill(0, 501, ['from' => '/a', 'to' => '/'])])->assertStatus(422);
    }

    private function key(array $scopes): string
    {
        $plain = WebserviceKey::generatePlain();
        WebserviceKey::issue(['name' => 'Migration', 'scopes' => $scopes, 'allowed_ips' => [], 'is_enabled' => true], $plain);

        return $plain;
    }

    private function product(string $sku): Product
    {
        $product = Product::query()->create([
            'type' => 'simple', 'sku' => $sku, 'price' => 10, 'stock_qty' => 3, 'is_enabled' => true,
            'visibility' => 'catalog_search', 'available_for_order' => true, 'show_price' => true, 'manage_stock' => true,
        ]);
        $product->translations()->create(['language_code' => 'en', 'name' => 'Migrated '.$sku, 'slug' => strtolower($sku)]);
        if (! UrlRewrite::query()->where('entity_type', 'product')->where('entity_id', $product->id)->exists()) {
            UrlRewrite::query()->create(['store_id' => null, 'language_code' => 'en', 'request_path' => strtolower($sku), 'entity_type' => 'product', 'entity_id' => $product->id]);
        }

        return $product;
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(40, 30);
        imagefill($image, 0, 0, imagecolorallocate($image, 30, 120, 200));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
