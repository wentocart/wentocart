<?php

namespace Tests\Feature;

use App\Domain\Installer\Models\ShopUrl;
use App\Http\Middleware\UseShopUrl;
use Composer\InstalledVersions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PlatformHardeningSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function primary(): ShopUrl
    {
        return ShopUrl::query()->where('is_primary', true)->orderBy('id')->firstOrFail();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function forgedHosts(): array
    {
        return [
            'foreign domain' => ['http://evil.example/'],
            'foreign domain https' => ['https://evil.example/'],
            'configured host, other port' => ['http://localhost:6666/'],
            'configured host, https downgrade target' => ['http://evil.example:443/'],
        ];
    }

    // M23: a forged Host header must not be persisted as the shop URL used in emails.
    #[DataProvider('forgedHosts')]
    public function test_forged_host_header_does_not_rewrite_primary_shop_url(string $url): void
    {
        $before = $this->primary()->only(['scheme', 'domain', 'port', 'physical_uri']);

        $this->get($url);

        $this->assertSame($before, $this->primary()->fresh()->only(['scheme', 'domain', 'port', 'physical_uri']));
        $this->assertStringNotContainsString('evil.example', $this->primary()->fresh()->root());
    }

    // M23: the configured host may still refresh the stored row (e.g. after APP_URL moved).
    public function test_configured_host_still_syncs_primary_shop_url(): void
    {
        config(['app.url' => 'http://shop.example']);
        $this->primary()->forceFill(['domain' => 'old.example', 'port' => null])->save();

        $this->get('http://shop.example/');

        $this->assertSame('shop.example', $this->primary()->fresh()->domain);
    }

    // M23: https must not be downgraded to http by a plain-http request.
    public function test_http_request_does_not_downgrade_https_shop_url(): void
    {
        config(['app.url' => 'https://shop.example']);
        $this->primary()->forceFill(['scheme' => 'https', 'domain' => 'shop.example', 'port' => null])->save();

        $this->get('http://shop.example/');

        $this->assertSame('https', $this->primary()->fresh()->scheme);
    }

    // M23: links built during a request with an unknown Host use the configured URL.
    public function test_links_for_unknown_host_use_configured_url(): void
    {
        $probe = function (string $url): string {
            $request = Request::create($url);
            $this->app->instance('request', $request);

            return (string) (new UseShopUrl)->handle($request, fn () => response(url('/reset')))->getContent();
        };

        $this->assertSame('http://localhost/reset', $probe('http://evil.example/'));
        $this->assertSame('http://localhost/reset', $probe('http://localhost.evil.example/'));
        $this->assertSame('http://localhost/reset', $probe('http://localhost/'));
    }

    // M24: the release zip is staged from git HEAD and refuses secret/dump files.
    public function test_release_zip_is_built_from_git_and_rejects_secret_files(): void
    {
        $script = (string) file_get_contents(base_path('package/build-install-zip.sh'));

        $this->assertStringContainsString('git -C "$ROOT" archive --format=tar HEAD', $script);
        $this->assertStringNotContainsString('tar -C "$ROOT" \\', $script, 'Staging must not tar the working tree.');
        $this->assertStringContainsString('check_release_tree "$STAGING"', $script);
        foreach (["'.env'", "'*.sql'", "'*.sqlite'", "'install-draft.json'", "'./storage/framework/*.json'", "'./storage/logs/*'", "'*/backups/*'"] as $pattern) {
            $this->assertStringContainsString($pattern, $script, "Release check must reject {$pattern}");
        }
        $this->assertSame(0, $this->bashSyntaxCheck(base_path('package/build-install-zip.sh')));
    }

    // M25: dependencies with known High advisories are at fixed versions.
    #[DataProvider('patchedPackages')]
    public function test_dependencies_are_at_patched_versions(string $package, string $minimum): void
    {
        $version = ltrim((string) InstalledVersions::getVersion($package), 'v');
        $this->assertTrue(version_compare($version, $minimum, '>='), "{$package} {$version} < {$minimum}");

        $lock = json_decode((string) file_get_contents(base_path('composer.lock')), true);
        $locked = collect($lock['packages'])->firstWhere('name', $package)['version'] ?? '0';
        $this->assertTrue(version_compare(ltrim($locked, 'v'), $minimum, '>='), "composer.lock pins {$package} {$locked}");
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function patchedPackages(): array
    {
        return [
            'graphql-php' => ['webonyx/graphql-php', '15.46.0'],
            'laravel' => ['laravel/framework', '13.48.0'],
            'http-foundation' => ['symfony/http-foundation', '7.4.27'],
            'guzzle' => ['guzzlehttp/guzzle', '8.8.1'],
        ];
    }

    // M26: the compose stack has no baked-in secrets and keeps backing services local.
    public function test_docker_compose_has_no_default_secrets_or_public_backends(): void
    {
        $this->requireRepoPath('docker-compose.yml');
        $compose = (string) file_get_contents(base_path('docker-compose.yml'));

        foreach (['MYSQL_PASSWORD: wento', 'MYSQL_ROOT_PASSWORD: wento', 'wento-meili-master', 'wentominio', 'ADMIN_PASSWORD: password', 'DB_PASSWORD: wento', 'POSTGRES_PASSWORD: wento'] as $weak) {
            $this->assertStringNotContainsString($weak, $compose);
        }
        foreach (['DB_PASSWORD', 'DB_ROOT_PASSWORD', 'REDIS_PASSWORD', 'MEILI_MASTER_KEY', 'MINIO_ROOT_USER', 'MINIO_ROOT_PASSWORD', 'ADMIN_PASSWORD'] as $var) {
            $this->assertStringContainsString('${'.$var.':?', $compose, "{$var} must be required");
        }
        $this->assertStringContainsString('--requirepass', $compose);
        foreach (['3306', '6379', '7700', '9000', '9001', '5432'] as $port) {
            $this->assertMatchesRegularExpression('/"127\.0\.0\.1:'.$port.':'.$port.'"/', $compose, "Port {$port} must bind to loopback");
            $this->assertDoesNotMatchRegularExpression('/"'.$port.':'.$port.'"/', $compose);
        }
        $this->assertStringNotContainsString('DB_PASSWORD: wento', (string) file_get_contents(base_path('docker/compose.pgsql.yml')));
        $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));
        $this->assertStringNotContainsString('ADMIN_PASSWORD:-password', $entrypoint);
        $this->assertStringNotContainsString('DB_PASSWORD:-wento', $entrypoint);
    }

    private function bashSyntaxCheck(string $path): int
    {
        exec('bash -n '.escapeshellarg($path).' 2>&1', $out, $code);

        return $code;
    }
}
